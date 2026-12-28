# Health bridge

Small Android app that reads Health Connect on the phone and posts it to Life Dashboard.

The dashboard address and the ingest token are typed into the app. Neither is in this repo.

## Sideload

1. Install Health Connect from the Play Store when the phone is on Android 13 or older. Android 14 and newer include it.
2. Download `health-bridge-apk` from the Health bridge workflow, or from the GitHub Release created by running that workflow by hand. The release tag is `health-bridge-<commit>`.
3. Allow install from unknown sources and open the APK.
4. Grant the Health Connect reads the app asks for: steps, sleep, heart rate, resting heart rate, and weight.
5. Enter the dashboard base URL (https only) and the bridge token from Settings → Health.

Sync runs about once an hour. Sync now posts immediately. The first run reads 30 days. Later runs use the Health Connect change token and re-read the days that changed.

## Cloudflare Access

If `POST /api/v1/health/ingest` sits behind Cloudflare Access, the phone cannot complete a browser login. The simplest fix is a Bypass policy for `/api/v1/health/ingest`. The ingest token still authenticates the request.

Alternatively, create an Access service token and paste the client id and secret into the optional fields in the app. Leave those fields blank when a Bypass policy is in place.

## Signing

Updates install over an older build only when both APKs use the same key.

The workflow signs a release APK when these repository secrets are set:

- `ANDROID_KEYSTORE_BASE64` — base64 of a PKCS12 keystore
- `ANDROID_KEYSTORE_PASSWORD`
- `ANDROID_KEY_ALIAS`
- `ANDROID_KEY_PASSWORD`

Create one stable keystore and keep it. Example, run on your own machine and then store the file as the secret:

```bash
keytool -genkeypair -keystore health-bridge.jks -storetype PKCS12 -alias health-bridge -keyalg RSA -keysize 2048 -validity 10000
base64 -w0 health-bridge.jks
```

If those secrets are missing, the workflow still builds an APK and signs it with the debug key. Say so in the job log. A debug-signed APK from one run will not replace a debug-signed APK from another run, and it will not replace a release-signed install.
