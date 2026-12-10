# Android release setup

Application ID: `com.kainattravels.kt_mobile_app`. Keep this ID for future updates.
The release variant uses a private upload key and rejects missing signing settings,
development environments, and HTTP API URLs. Debug builds remain available without
an upload key. Release network traffic must use HTTPS.

## Upload key

On 6 November 2026 the owner confirmed a **new listing** for
`com.kainattravels.kt_mobile_app`. A new RSA upload key was generated locally at
`android/upload-keystore.jks`, alias `upload`, with private credentials in
`android/key.properties`. Both files are Git-ignored and have owner-only file
permissions. Back up both securely before uploading. Reuse this key for future
updates; do not regenerate it. The legacy `com.techhord.kainattravels` app is a
different listing and was observed as removed in Console.

On another machine, restore the existing upload key and configure it from
`kt_mobile_app/` (do not overwrite an already configured file):

```bash
cp android/key.properties.example android/key.properties
```

Set the existing keystore path, alias, and passwords in `android/key.properties`.
`storeFile` resolves from `android/`, or accepts an absolute path. Both this file
and keystores under `android/` are ignored by Git. Back them up securely. Never put
them in the backend upload or share passwords in chat. Signing can wait until
local testing against the uploaded backend is complete.

## Production build

Use Flutter 3.44.0 or later. Its Android embedding skips the legacy status bar,
navigation bar, and navigation bar divider color setters on Android 15 and later.
Earlier Android versions still use those methods for compatibility.

Android release builds use Android Gradle Plugin 9.2.1 and Gradle 9.4.1.
R8 optimizes the release code and removes unused resources in the same pass.
Use JDK 17 or later to run Gradle.

Create the ignored `dart_defines.production.json` locally with the deployment's
approved API URL. The current configuration is:

```json
{
  "APP_ENV": "production",
  "API_BASE_URL": "https://mobile-api.kainattravels.com/api/mobile/v1"
}
```

Do not add credentials to this file. Production disables development network logs.

```bash
flutter pub get
flutter analyze
flutter test
flutter build appbundle --release --dart-define-from-file=dart_defines.production.json
flutter build apk --release --dart-define-from-file=dart_defines.production.json
```

- Google Play: `build/app/outputs/bundle/release/app-release.aab`.
- Device testing: `build/app/outputs/flutter-apk/app-release.apk`.
- Increase the build number in `pubspec.yaml` or pass `--build-number=N` for each
  Play upload. It must exceed the last uploaded version code.
- Previously installed debug-signed APKs cannot be upgraded with the new key;
  uninstall the test app first (this removes its local session/preferences).

## Test build

Version 1.0.7 (build 8) adds supported-input validation before passenger saving
and checkout, preserves unsupported saved/profile gender values, and offers
call-centre booking assistance. It includes the existing API-origin security
guards. Signed release artifacts are under `build/play-release/1.0.7-8/`; see
`PLAY_STORE_READINESS.md` for verification and remaining acceptance gates.

For subsequent builds, update `pubspec.yaml` with a version code greater than any
already uploaded, then run `bash tool/build_android_release.sh`. This runs
analysis, tests, and signed AAB/APK builds without uploading them.

Version 1.0.6 (build 7) improves notification registration, foreground alerts,
cold-start notification routing, and session isolation. The search screen now
shows only the supported one-way journey option. This build retains the
production API settings; iOS Firebase/APNs configuration and release signing
remain separate setup requirements.

Version 1.0.5 (build 6) includes refreshed schedule cards and booked-seat colours,
responsive Home and authentication layouts, media refreshes, updated icons and
startup motion, Android biometric setup guidance, in-app legal pages, and the
Travel Points wallet label. It retains verified signup
and replacement-token persistence from 1.0.4 (build 5).
It requires the pending-registration migration and matching backend authentication,
schedule arrival, and booked-gender changes documented in `MOBILE_DEPLOYMENT.md`.
Without a configured
upload key, produce an installable debug-signed Android APK and an iOS simulator
app using the same API configuration:

```bash
flutter build apk --debug --dart-define-from-file=dart_defines.production.json
flutter build ios --simulator --debug --dart-define-from-file=dart_defines.production.json
```

Outputs: `build/app/outputs/flutter-apk/app-debug.apk` and
`build/ios/iphonesimulator/Runner.app`. These are test builds, not store releases.
Face ID and fingerprint behavior still require verification on physical devices.

## Backend deployment dependency

Deploy the separate `mobile-backend` worktree. Follow its `MOBILE_DEPLOYMENT.md`.
Verify `/api/mobile/v1/app/config` returns JSON, then test passenger login, a quote,
provider checkout, return to the app, and backend-confirmed ticket status.
Payments are controlled by the API's `payment_methods` and `payment_preview` fields;
there is no Flutter switch that bypasses backend payment verification.

See [Flutter's Android release guide](https://docs.flutter.dev/deployment/android)
for Play App Signing and upload instructions.
