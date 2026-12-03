# Security and release signing

- Never commit the Android release keystore, passwords, or signing properties.
- The package/application ID is permanently set to `com.okean.smena`. Changing it creates a different Android app and prevents in-place updates.
- Every release update must use the exact same keystore and key alias. Losing the keystore means ordinary APK updates signed with the original identity are no longer possible.
- Configure these GitHub Actions repository secrets before producing a distributable release:
  - `ANDROID_KEYSTORE_BASE64`: base64-encoded release keystore
  - `ANDROID_KEYSTORE_PASSWORD`
  - `ANDROID_KEY_ALIAS`
  - `ANDROID_KEY_PASSWORD`
- The workflow increments Android `versionCode` using the GitHub Actions run number.
- Until signing secrets are configured, CI creates a debug APK only. It is suitable for internal testing, not as the permanent release identity.
- Employee records are currently stored locally on each device. There is no account system, central server, administrator console, or cross-device synchronization in this version. Back up data before changing or resetting a device.
