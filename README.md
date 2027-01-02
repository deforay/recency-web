# Recency Web App


#### How do I get set up?
* Download the Source Code and put it into your server's root folder (www or htdocs).
* Create a database and load the schema: `mysql recency_web < sql/schema.sql`
* Copy `config/autoload/local.php.dist` to `config/autoload/local.php` and set the database parameters
* Copy `config/autoload/custom.local.php.dist` to `config/autoload/custom.local.php` and set this install's URLs, email account and cross-login settings
* Git ignores both copies. Never put a real password, salt or token in a tracked file: this repository is public
* Run `composer install`, then `composer migrate` to apply the schema changes made since `sql/schema.sql`

#### One sign-in for Recency and InteLIS
A user who signs in to one app can open the other one from the link in its header. Each app needs three settings.

1. Make one key: `openssl rand -hex 32`
2. In InteLIS, set these in `configs/config.production.php`:
   ```php
   $systemConfig['recency']['crosslogin'] = true;
   $systemConfig['recency']['url'] = 'https://recency.example.org';
   $systemConfig['recency']['authKey'] = 'the key from step 1';
   ```
3. In Recency, set these in `config/autoload/custom.local.php`:
   ```php
   'vlsm' => [
       'crosslogin' => true,
       'domain' => 'https://intelis.example.org',
       'auth-key' => 'the key from step 1',
   ],
   ```
4. Give each user the same login in both apps: the email address in Recency must be the login ID in InteLIS. Then edit the user in Recency and select "Check the password in InteLIS". Keep one administrator on "Check the password in Recency", so that somebody can sign in when InteLIS is down.

To check it, sign in to Recency with the InteLIS password and click **InteLIS** in the header. InteLIS opens without asking for a password. Then sign out, sign in to InteLIS and click the Recency link there.

If InteLIS asks for a password, check that the key is the same in both apps and that both addresses are right.

#### Updating an install
* Run `composer refresh`. It rebases onto origin, reinstalls the packages and runs `composer post-update`, which applies pending migrations.
* `composer migrate-status` lists pending migrations. `composer migrate-dry-run` shows what would run.
* Migrations are in `migrations/`, named `<semver>-<slug>.sql`. See `migrations/1.0.0-baseline.sql` for the rules.
* Ensure that the apache rewrite module is enabled
* Create a virtual host pointing to the public folder of the source code. You can see an example below : 

```
<VirtualHost *:80>
   DocumentRoot "C:\wamp\www\recency-web\public"
   ServerName recency

   <Directory "C:\wamp\www\recency-web\public">
       Options Indexes MultiViews FollowSymLinks
       AllowOverride All
       Order allow,deny
       Allow from all
   </Directory>
</VirtualHost>
```

#### Next Steps
* Please add the Province, Districts, Cities manually in the database. In the near future, we will add UI to add these
* Once you have the application set up, you can visit the recency URL http://recency/ and log in with the credentials recencyadmin@example.com and 12345
* Now you can start adding Users, facilities and set up global config.

#### Who do I talk to?
You can reach us at amit (at) deforay (dot) com


