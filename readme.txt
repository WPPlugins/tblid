=== TBLID – Touch Biometric Login ===
Contributors: boomstable
Tags: login, passwordless, biometric, qr code, fingerprint
Requires at least: 6.2
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 2.3.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Passwordless login: scan the QR code with the TBLID app and confirm with your fingerprint.

== Description ==

TBLID (Touch Biometric Login ID) lets your users log in without typing a password. The login page shows a QR code; the user scans it with the free TBLID app, confirms with a fingerprint, and the browser that shows the code is logged in.

**How it works**

* **Link a phone (once).** The user logs in normally and clicks "Link my phone" on the account page (or in the wp-admin profile). The app creates a key pair in the Android Keystore that can only be used after a fingerprint scan. Only the public key is sent to your site.
* **Log in.** The login page shows a QR code with a one-time challenge. The app shows which site, browser and IP address want to log in, asks for a fingerprint and signs the challenge. Your site verifies the signature and logs in the browser that shows the code, and only that browser.
* **On the phone itself?** A button "Open in the TBLID app" opens the app directly, no scanning needed.

**Features**

* Account page for your customers via the `[tblid_account]` shortcode: log in (QR code or password), sign up, link and unlink phones, all within the design of your theme.
* Optional self sign-up with spam protection (honeypot, time check and a simple sum), no external captcha service.
* Customers (users who cannot edit posts) can be kept out of wp-admin and the admin bar.
* QR code on `wp-login.php` and via the `[tblid]` shortcode.
* Admin page with all linked phones; unlink a lost phone with one click.
* No external services: the app talks directly to your own site over HTTPS.

**Security**

* Every QR code is valid for 2 minutes and can be used only once.
* A login can only be redeemed by the browser that showed the QR code (HttpOnly cookie), so a leaked QR code does not log in somebody else's browser.
* The signed message contains your site's host name: a QR code of another site results in an invalid signature.
* The private key never leaves the phone and is invalidated by Android when a new fingerprint is added.
* Linking a phone needs a fresh login (less than 10 minutes ago) or the password, so a stolen session cookie alone cannot add a phone. The user gets an email whenever a phone is linked.
* A password reset unlinks all phones of that user (filter `tblid_unlink_on_password_reset`).
* TBLID logins go through the normal `authenticate` filter, so plugins that block, suspend or lock out users also apply to TBLID. Use the `tblid_allow_login` filter for your own rules.

Note: like every QR login, somebody could show a genuine QR code on a fake page and ask a victim to scan it. That is why the app shows the site, browser and IP address before asking for the fingerprint, and warns clearly when the browser is on a different network than the phone; users should only approve logins they start themselves. Behind a reverse proxy that does not restore the visitor IP, use the `tblid_client_ip` filter, otherwise this check cannot work.

**Requirements**

* HTTPS on your site.
* The free [TBLID app for Android](https://play.google.com/store/apps/details?id=nl.tblid.app), available on Google Play (a phone with a fingerprint sensor). An iOS app is not available yet.

== Installation ==

1. Install and activate the plugin.
2. A page "My account" with the `[tblid_account]` shortcode is created automatically. You can choose another page under **TBLID → Settings**.
3. Add the account page to your menu.
4. Install the [TBLID app from Google Play](https://play.google.com/store/apps/details?id=nl.tblid.app), log in, open the account page and click **Link my phone**.

== Frequently Asked Questions ==

= Does the plugin use an external service? =

No. The QR code contains a URL of your own site and the app sends the signed approval directly to your site. Nothing is sent to us or to third parties.

= What happens if a user loses their phone? =

The user can still log in with a password and unlink the phone on the account page. Administrators can unlink any phone under **TBLID → Linked phones**.

= I added a fingerprint and the app says the key is invalid =

Android invalidates fingerprint-bound keys when a new fingerprint is enrolled. Remove the account in the app and link the phone again.

= Can I keep using passwords? =

Yes. TBLID is an extra way to log in; the normal password login keeps working.

= Where do people get the app? =

The Android app is free on [Google Play](https://play.google.com/store/apps/details?id=nl.tblid.app). The account page links to it. You can change the link under **TBLID → Settings → App download link**. Scanning a TBLID code with a normal camera app also leads there.

== Screenshots ==

1. Account page: log in with your phone or with a password.
2. Linking a phone on the account page.
3. Admin page with all linked phones.
4. Settings.

== Changelog ==

= 2.3.0 =
* Security: linking a phone needs a login of less than 10 minutes ago or the password (max. 5 wrong attempts per 15 minutes).
* Security: email to the user when a phone is linked.
* Security: a password reset unlinks all phones of that user.
* Security: TBLID logins now run the `authenticate` filter, so blocking and lock-out plugins also apply; new filter `tblid_allow_login`.
* Security: the login info for the app says whether the browser is on the same network as the phone, so the app can warn about relayed QR codes; new filter `tblid_client_ip`.
* Link status can only be read by the user the link code belongs to.

= 2.2.7 =
* Fix: moved the one-time "create account page" step from `init` (every request) to `admin_init`, and wrapped it in a try/catch so a fatal error raised by another active plugin's own hooks (reported during review: WooCommerce's autoloader failing to load `ProductStatus.php` while we called `wp_insert_post()`) can no longer break the dashboard; it now logs and retries on the next admin load instead.

= 2.2.6 =
* Readme: list the WordPress.org account that maintains the plugin as contributor.

= 2.2.5 =
* Multilingual sites: use the Polylang and WPML functions directly instead of a WPML filter.

= 2.2.4 =
* Code annotations for the WordPress.org Plugin Check (WPML filter).

= 2.2.3 =
* Default app link points to the Google Play package nl.tblid.app.

= 2.2.2 =
* Admin menu icon, plugin icon and banner use the TBLID logo.

= 2.2.1 =
* Multilingual sites (WPML, Polylang): the account page and the app download page follow the visitor's language.
* New filter `tblid_app_url`.

= 2.2.0 =
* English source strings with Dutch translation.
* Setting for the app download link.
* Readme and coding standards for the WordPress.org plugin directory.

= 2.1.0 =
* Account page `[tblid_account]`: log in, sign up and link phones on the website itself.
* Admin page TBLID with settings and linked phones.
* Customers are kept out of wp-admin (optional).

= 2.0.0 =
* Completely rewritten: signed challenge with a fingerprint-bound key, browser binding, unlinking.

== Upgrade Notice ==

= 2.3.0 =
Security hardening: password or fresh login needed to link a phone, email on linking, phones unlinked after a password reset.

= 2.2.0 =
Prepared for the WordPress.org plugin directory; adds an app download link setting.

== Third-party code ==

* QRCode.js by davidshimjs (https://github.com/davidshimjs/qrcodejs), MIT license, see `assets/js/qrcode-LICENSE.txt`.
