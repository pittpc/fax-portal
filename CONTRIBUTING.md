# Contributing

Bug reports, fixes and new carriers are welcome.

**Reporting a bug.** Open an issue with the version (**Admin > System status**), what you did, what happened and what you expected. Leave out real names, fax numbers and documents. Security problems go [somewhere private](SECURITY.md).

**Sending a change**

1. For anything big, open an issue first, so you don't build something that doesn't fit.
2. Read [the technical notes](docs/technical-notes.md). It's plain PHP with no framework, and it's meant to stay that way.
3. Run [the tests](tests/README.md), and add checks for what you changed.
4. Describe it in [CHANGELOG.md](CHANGELOG.md) in words an MSP's technician would use. Details about the code go under "For developers".

**A few rules the code keeps**

- Clients never see a carrier's name. Anything a carrier sends back goes through `carrierless()` before a client can read it.
- Every fax a page shows goes through `faxScope()` or `findFaxForUser()`, so nobody sees another office's.
- Stored documents are opened with `openFaxPdf()`, since they may be encrypted.
- A change to the tables is a new numbered file in `sql/updates/`. The same change goes into `sql/schema.sql`, and `SCHEMA_NEEDED` in `src/db.php` goes up with it. Never edit an update that's been released.
- Nothing about one particular MSP goes into the code. Names, addresses and looks belong in the settings.

**License.** What you send in is under the [AGPL v3](LICENSE), like the rest.

## Making a release

1. Set the version in `src/version.php`: the year and month, like `26.12`, then `26.12.1` for the next one that month.
2. Rename "Next" in `CHANGELOG.md` to that version.
3. Commit, wait for the tests on GitHub, then:
   ```
   git tag 26.12 && git push origin 26.12
   gh release create 26.12 --title "Fax Portal 26.12" --notes-file <(sed -n '/^## 26.12$/,/^## /{/^## /!p}' CHANGELOG.md)
   ```
