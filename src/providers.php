<?php
/*
 * Fax providers: the carriers faxes go through. Skyetel is the only one so far.
 *
 * Each provider is one class in src/providers/, extending FaxProvider, in a file named after it: AcmeProvider.php holds
 * AcmeProvider and its key is "acme". Putting the file there is all it takes: it gets its own tab under Admin > Settings,
 * and once its settings are filled in it's checked every minute and can be picked for fax numbers. docs/technical-notes.md has a
 * walk-through (Adding another fax provider).
 *
 * A number belongs to one provider (fax_numbers.number_provider), and faxes from it go out through that one. Each fax
 * remembers who carried it (faxes.fax_provider), so moving a number later doesn't affect its past faxes.
 *
 * Clients never see any provider's name: carrierless() takes them all out.
 */

/**
 * Something went wrong at, or on the way to, a provider. The message is shown to admins.
 * $notSent: it's certain the provider never took the fax (it couldn't be reached at all, or said to come back later), so
 * trying again can't make it go out twice. Leave it false when in doubt, such as when the connection broke halfway.
 */
class FaxProviderException extends RuntimeException
{
    public bool $notSent = false;

    public static function notSent(string $message, int $code = 0): static
    {
        $e = new static($message, $code);
        $e->notSent = true;
        return $e;
    }
}

abstract class FaxProvider
{
    // ------------------------------------------------------------ every provider has these

    /** What admins see it called */
    abstract public function name(): string;

    /** Are the settings it needs filled in? Only then is it used. */
    abstract public function configured(): bool;

    /**
     * Its tab under Admin > Settings: ['icon' => 'bi-cloud', 'fields' => [...]], like the others in settingsSchema().
     * Start every field with the provider's key ('acme.token'), use type 'secret' for keys and passwords (they're stored
     * encrypted), and read them with config('acme.token'). Settings an old config.php doesn't have come back as null.
     */
    abstract public function settings(): array;

    /** Checks the saved settings against the provider. Returns a sentence to show, or throws. */
    abstract public function test(): string;

    /**
     * Sends a PDF from one 10-digit number to another. Throws when the provider doesn't take it (see
     * FaxProviderException::notSent(), which lets planned faxes be tried again). Returns what it said:
     *   id      its id for the fax, when it gives one right away
     *   callid  another reference that shows up in its records later, when there's no id yet
     *   status, detail  in its own words
     */
    abstract public function send(string $fromDigits, string $toDigits, string $pdfPath): array;

    /**
     * Asks for faxes that are new or have changed, and gives each one to saveFaxRecord(). Runs every minute.
     * Returns how many were ['new' => 0, 'updated' => 0].
     */
    abstract public function poll(): array;

    /** Saves the PDF of one of its faxes to $dest, or throws */
    abstract public function download(string $remoteId, string $dest): void;

    // ------------------------------------------------------------ and these when it can

    /** Its live record of one fax, as it sends it, for Debug view. Null when it has none. */
    public function find(string $remoteId): ?array
    {
        return null;
    }

    /** One of its records in the form saveFaxRecord() takes */
    public function read(array $record): array
    {
        return $record;
    }

    /**
     * The numbers on the account, for the Add number window. Each: id, digits (10), note (its label there),
     * fax (true when faxes to it already come to this provider's fax service), and elsewhere (the name of another service
     * it's sent to instead, or ''). None: people type the number.
     */
    public function numbers(): array
    {
        return [];
    }

    /** Turns fax on for a number that has fax => false */
    public function turnOnFax(string $numberId): void
    {
        throw new FaxProviderException($this->name() . ' can\'t turn on fax from here');
    }

    /** Its own clean-up after records were saved. Returns what it did, for the log. */
    public function tidy(): array
    {
        return [];
    }

    /** Extra lines for Admin > System status: label => value */
    public function facts(): array
    {
        return [];
    }

    /** Something an admin should know about how it's working, for System status, or null */
    public function notice(): ?string
    {
        return null;
    }
}

// ---------------------------------------------------------------- which ones there are

/** Every provider there's code for, by key, Skyetel first */
function faxProviders(): array
{
    static $all = null;
    if ($all === null) {
        $all = [];
        foreach (glob(__DIR__ . '/providers/*Provider.php') ?: [] as $file) {
            require_once $file;
            $class = basename($file, '.php');
            $all[strtolower(substr($class, 0, -strlen('Provider')))] = new $class();
        }
        uksort($all, fn ($a, $b) => [$a !== 'skyetel', $a] <=> [$b !== 'skyetel', $b]);
    }
    return $all;
}

/** The ones that are set up */
function activeFaxProviders(): array
{
    return array_filter(faxProviders(), fn (FaxProvider $p) => $p->configured());
}

/** Is there a choice to make when adding a number? */
function severalFaxProviders(): bool
{
    return count(activeFaxProviders()) > 1;
}

function defaultFaxProvider(): string
{
    return (string) (array_key_first(activeFaxProviders()) ?? array_key_first(faxProviders()));
}

function faxProvider(string $key): FaxProvider
{
    return faxProviders()[$key] ?? throw new FaxProviderException('There\'s no code for the fax provider "' . $key . '" in src/providers');
}

/** For admins. Also works for a provider whose file is gone. */
function faxProviderName(?string $key): string
{
    return isset(faxProviders()[(string) $key]) ? faxProviders()[$key]->name() : ucfirst((string) $key);
}

/** "Skyetel", or "Skyetel and Acme" when several are set up. For admins. */
function faxProviderNames(string $and = 'and'): string
{
    $names = array_map(fn (FaxProvider $p) => $p->name(), array_values(activeFaxProviders() ?: [defaultFaxProvider() => faxProvider(defaultFaxProvider())]));
    $last = array_pop($names);
    return $names ? implode(', ', $names) . ' ' . $and . ' ' . $last : $last;
}
