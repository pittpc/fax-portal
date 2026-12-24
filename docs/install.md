# Installing Fax Portal

The web server should only ever show the `public` folder. Everything else (the code, `config.php`, stored faxes) has to stay out of reach of the web, so set the web root before you fill anything in.

In these steps, replace `fax.example.com` with the portal's address.

- [On HestiaCP](#on-hestiacp)
- [On a plain Debian or Ubuntu server](#on-a-plain-debian-or-ubuntu-server)
- [First sign-in](#first-sign-in)
- [Updating](#updating)
- [Good to know](#good-to-know)

## On HestiaCP

Replace `USER` with the Hestia user. Run the commands as root.

1. **Install what it uses:** `apt install git qpdf`. For Word and Excel files, also `apt install libreoffice-writer-nogui libreoffice-calc-nogui libreoffice-draw-nogui`.

2. **Add the web domain** in Hestia and turn on SSL (Let's Encrypt).

3. **Get the portal** into the domain's `public_html`:
   ```
   cd /home/USER/web/fax.example.com/public_html
   rm -f index.html robots.txt
   sudo -H -u USER git clone https://github.com/pittpc/fax-portal.git .
   ```

4. **Set the web root.** Edit the web domain, open **Advanced Options**, turn on **Custom document root**, point it at the same domain and type `public` as the directory. Or:
   ```
   /usr/local/hestia/bin/v-change-web-domain-docroot USER fax.example.com fax.example.com public
   ```
   Open `https://fax.example.com/config.sample.php`. It has to say "not found". If it doesn't, the web root is wrong.

5. **Add a database** in Hestia. It puts `USER_` in front of the names. Load the tables:
   ```
   mysql -u USER_fax -p USER_fax < sql/schema.sql
   ```

6. **Fill in the database** in a config file of your own:
   ```
   sudo -H -u USER cp config.sample.php config.php
   chmod 640 config.php
   nano config.php
   ```
   Only the `db` part at the top is needed. For Word and Excel files, also set `soffice_path` to `/usr/bin/soffice`.

7. **Make your own account:**
   ```
   sudo -H -u USER php bin/create_admin.php you@example.com "Your Name"
   ```

8. **Add a cron job** in Hestia for USER, every minute (`* * * * *`). It picks up new faxes and sends the emails:
   ```
   php /home/USER/web/fax.example.com/public_html/cron/poll.php >/dev/null
   ```

Go on with [First sign-in](#first-sign-in).

## On a plain Debian or Ubuntu server

Run the commands as root.

1. **Install what it uses:**
   ```
   apt install git qpdf mariadb-server php-cli php-fpm php-mysql php-curl php-gd php-mbstring php-zip
   ```
   and `nginx` or `apache2`. For Word and Excel files, also `libreoffice-writer-nogui libreoffice-calc-nogui libreoffice-draw-nogui`.

2. **Get the portal,** and let the web server write in its storage folder:
   ```
   git clone https://github.com/pittpc/fax-portal.git /var/www/fax-portal
   cd /var/www/fax-portal
   chown -R www-data:www-data storage
   chmod -R o-rwx storage
   ```

3. **Make a database** (choose your own password):
   ```
   mysql -e "CREATE DATABASE fax_portal CHARACTER SET utf8mb4; CREATE USER fax_portal@localhost IDENTIFIED BY 'choose-a-password'; GRANT ALL ON fax_portal.* TO fax_portal@localhost"
   mysql fax_portal < sql/schema.sql
   ```

4. **Fill in the database** in a config file of your own:
   ```
   cp config.sample.php config.php
   chown root:www-data config.php
   chmod 640 config.php
   nano config.php
   ```
   Only the `db` part at the top is needed. For Word and Excel files, also set `soffice_path` to `/usr/bin/soffice`.

5. **Make your own account:** `php bin/create_admin.php you@example.com "Your Name"`

6. **Add the every-minute job.** It picks up new faxes and sends the emails:
   ```
   echo '* * * * * www-data php /var/www/fax-portal/cron/poll.php >/dev/null' > /etc/cron.d/fax-portal
   ```

7. **Set up the site** in nginx or Apache, then get a certificate with `certbot`.

   nginx, in `/etc/nginx/sites-available/fax-portal` (check the PHP version in `fastcgi_pass`):
   ```nginx
   server {
       listen 80;
       server_name fax.example.com;
       root /var/www/fax-portal/public;
       index index.php;
       client_max_body_size 30m;

       location ~ /\.(?!well-known/) {
           deny all;
       }
       location / {
           try_files $uri $uri/ =404;
       }
       location ~ \.php$ {
           include snippets/fastcgi-php.conf;
           fastcgi_pass unix:/run/php/php8.3-fpm.sock;
           fastcgi_read_timeout 180s;
       }
   }
   ```
   ```
   ln -s /etc/nginx/sites-available/fax-portal /etc/nginx/sites-enabled/
   nginx -t && systemctl reload nginx
   ```

   Apache, in `/etc/apache2/sites-available/fax-portal.conf` (check the PHP version in `SetHandler`):
   ```apache
   <VirtualHost *:80>
       ServerName fax.example.com
       DocumentRoot /var/www/fax-portal/public
       <Directory /var/www/fax-portal/public>
           Require all granted
           Options -Indexes
       </Directory>
       <FilesMatch "^\.">
           Require all denied
       </FilesMatch>
       <FilesMatch \.php$>
           SetHandler "proxy:unix:/run/php/php8.3-fpm.sock|fcgi://localhost"
       </FilesMatch>
   </VirtualHost>
   ```
   ```
   a2enmod proxy_fcgi && a2ensite fax-portal && systemctl reload apache2
   ```

## First sign-in

1. **Sign in** at `https://fax.example.com`. The dashboard lists what still has to be filled in under **Admin > Settings**:
   - **General:** the portal's address, your company's name, and how clients reach you.
   - **Logo and color:** optional, to make it look like yours.
   - **Skyetel:** the API SID and secret, from the Skyetel portal under Settings > API Keys. Then press **Test Skyetel**.
   - **Email:** the address emails come from. Leave the SMTP server empty to use the server's own mail, or fill in an account. Then press **Send a test email**.
2. **Open Admin > System status.** Every check should be green, apart from optional ones you don't need.
3. **Add your first client:** see [Setting up a client](guide.md#setting-up-a-client).
4. **Send and receive a few real faxes** before you give anyone an account. [Check against real faxes](guide.md#before-relying-on-it-check-against-real-faxes) says what to look for.
5. **Set up a backup** that includes the database and `storage/secret.key`: see [Backup and restore](guide.md#backup-and-restore).

## Updating

Back up the database, then:
```
cd /var/www/fax-portal
git pull && php bin/update_db.php
```
On HestiaCP it's `cd /home/USER/web/fax.example.com/public_html`, then `sudo -H -u USER git pull && sudo -H -u USER php bin/update_db.php`.

Run both every time. The second command does nothing when there's nothing to do. In between, people may see a "Back in a minute" page, and new faxes wait at the carrier.

[CHANGELOG.md](../CHANGELOG.md) says what's new and whether an update needs anything else from you. **Admin > System status** shows the version you have.

## Good to know

**Settings.** Whatever you save under **Admin > Settings** takes priority over `config.php`. The database, storage folder, qpdf and LibreOffice are only in `config.php`, since changing them needs access to the server anyway.

**Upload limits.** `public/.user.ini` raises PHP's limits to fit 20 MB of attachments, on servers that run PHP through FPM. If System status still says they're too low, set `upload_max_filesize = 25M` and `post_max_size = 30M` in the site's PHP settings.

**Visitor addresses behind a proxy.** With nginx in front of Apache on the same server, as on HestiaCP, the portal works out each visitor's real address by itself. If there's a proxy on another machine, add its address under **Settings > Security**. System status says when that's needed.
