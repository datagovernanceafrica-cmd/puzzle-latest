# Safe Words for Android

Developed by Data Governance Africa.

This repository turns the Safe Words game into an Android app with GitHub Actions. You do not need Android Studio. The app talks to your cPanel leaderboard at
`https://datagovernance.africa/privacy-puzzle/api.php`.

## Before you start: update api.php on cPanel (one time)

The app runs inside Android, so your server must allow it to call the API.
Upload the new `api.php` that came with this package to your `privacy-puzzle` folder on cPanel and overwrite the old one.
Do not touch `config.php`, `admin.php` or the `data` folder.
Check it: open `https://datagovernance.africa/privacy-puzzle/api.php?a=ping`. You should still see `{"ok":true,"sqlite":true,"writable":true}`.

## Get a test app (debug APK) in about 5 minutes

1. Create a free account at github.com and make a new **private** repository, for example `safe-words-android`.
2. Upload every file and folder from this package into it (use **Add file > Upload files**). Keep the hidden `.github` folder, because it holds the build instructions.
3. Open the **Actions** tab, choose **Build Safe Words Android** and press **Run workflow**. It also runs on every upload.
4. When the run finishes (about 5 to 10 minutes), open it and download **SafeWords-debug-apk** under Artifacts. Unzip it to get `app-debug.apk`.
5. Send the APK to an Android phone and open it. Android will ask you to allow installs from that source. Allow it for this one install.

## Publish on Google Play (signed release)

Google Play needs a signed app bundle (`.aab`), not the debug APK.

1. Make a signing key on any computer with Java installed. Keep this file and its passwords safe forever. If you lose them, you cannot update the app:
   `keytool -genkeypair -v -keystore release.keystore -alias safewords -keyalg RSA -keysize 2048 -validity 10000`
2. Turn the key into text: `base64 -w0 release.keystore` (on a Mac use `base64 -i release.keystore`).
3. In your GitHub repository open **Settings > Secrets and variables > Actions** and add four secrets:
   - `ANDROID_KEYSTORE_BASE64`: the text from step 2
   - `ANDROID_KEYSTORE_PASSWORD`: the keystore password
   - `ANDROID_KEY_ALIAS`: `safewords` (or the alias you chose)
   - `ANDROID_KEY_PASSWORD`: the key password
4. Run the workflow again. It now also produces **SafeWords-release** with `SafeWords-signed.apk` (installable) and `SafeWords-play-store.aab` (upload this to Google Play Console).
5. Every build gets a higher version number automatically, as Google Play requires.

A Google Play developer account has a one-time fee. New personal accounts may need a testing period before publishing. Check Google's current rules.

## If your website address changes

Open `www/index.html`, find the line starting `const API=` near the top of the script, and change the address. Then build again.

## What is in this package

- `www/index.html`: the game
- `capacitor.config.json`, `package.json`, `package-lock.json`: app settings
- `assets/`: the app icon pictures. The build turns them into every Android icon size automatically
- `.github/workflows/build-android.yml`: the build instructions for GitHub
- `api.php`: the updated server file to upload to cPanel (see above)

## Notes

- The app uses the default Capacitor app icon. A custom icon can be added later.
- Players keep one account per phone. Clearing the app's data or reinstalling starts a new account.

## Changing the app icon

Replace the three pictures in `assets/` (`icon-only.png`, `icon-foreground.png`, `icon-background.png`, each 1024 x 1024) and commit. The next build uses them.
