# Health bridge

The Life Dashboard phone app. It sends Health Connect readings to the dashboard, logs water, AG1, coffee, meals, pee, and bowel movements, starts, shows, and rings timers, shows your todos and shopping list, runs automations you picked, saves what you share from other apps, and shows alerts and other notifications from the dashboard. It can also report where the phone is, when you turn that on.

The dashboard address and the token are typed into the app. Neither is in this repo. The folder and the application id keep the old name, so an update installs over the old app.

## What is where

- The main screen has water with AG1 and coffee, todos and shopping, meals, the pee and bowel logs, timers, the last health sync with **Sync now** and **Load older data**. **Details** under the last sync opens how many of each kind were sent. **Open dashboard** opens the web app in the browser.
- The settings button at the top right opens the address, token, Cloudflare Access fields, sync interval, Health Connect access, notifications, and location.
- **Automations** opens the page with the automations picked for the phone.
- There are six widgets. **Water** shows today's total and has two quick add buttons, AG1, and Coffee. **Bowel log** has one button for each Bristol type, 1 (hard) to 7 (watery), and says when the last one was. **Pee log** has one button, and shows how many today and when the last one was. **Timers** shows the next timer to finish with pause and stop, or three quick starts. **Todos and shopping** shows either list to check off, with Undo for 5 minutes and a plus that opens the app. **Automations** is one 1x1 button for one automation, or for the page with all of them. Add them from the Home screen's widget list, under Life dashboard.

## Sideload

1. Install Health Connect from the Play Store when the phone is on Android 13 or older. Android 14 and newer include it.
2. Download `health-bridge-apk` from the Health bridge workflow, or from the GitHub Release created by running that workflow by hand. The release tag is `health-bridge-v<version>-<build>`.
3. Allow install from unknown sources and open the APK.
4. Grant the Health Connect reads the app asks for. The app syncs every granted type and skips a type that is denied or missing on that phone.
5. Enter the dashboard base URL (https only) and the bridge token from Settings → Health. The token stays the same after an update. Each dashboard deploy adds what a newer app needs to it.
6. Allow notifications when the app asks, or no timer can ring.
7. In the app's settings, under **Alerts while the app is closed**, tap **Let it run in the background** and allow it. On a Samsung, also add the app to **Never sleeping apps** (the phone's Settings, Battery, Background usage limits).

Supported reads: steps, steps cadence, sleep, heart rate, resting heart rate, HRV, weight, body fat, lean mass, bone mass, body water, BMR, height, SpO2, respiratory rate, blood pressure, body temperature, skin temperature, basal body temperature, VO2 max, exercise, planned exercise, speed, power, cycling cadence, active and total calories, distance, floors, elevation, wheelchair pushes, hydration, nutrition, blood glucose, and mindfulness. Cycle records are not requested.

Sync runs about once an hour. Sync now posts immediately. The first run reads 30 days. Later runs use the Health Connect change token and re-read the days that changed. A changed record from before the last 30 days has its own month read, not every day since. Large batches are posted in chunks of at most 400 records. A replace window for a kind is sent only with the first chunk of that kind.

**Load older data** reads everything Health Connect has from before the last 30 days, one month at a time, the newest first. Health Connect gives an app only 30 days, so it first asks for **Access past data**. It finds the oldest record, shows how far it is, goes on with the app closed, and picks up where it stopped after a restart or a lost connection. After five failed tries it stops and says why, and **Go on loading older data** continues. It only adds: nothing on the dashboard is cleared, and loading twice counts nothing twice. Heart rate from the past is one row a day with the average, lowest, and highest, and hourly steps are not loaded. It cannot find what Samsung Health never gave to Health Connect. For that, import a Samsung Health export on the dashboard, Settings → Health.

## Updates

The app reads this repository's public releases page twice a day, and when **Check for updates** is tapped in its settings. A newer build shows a card with an **Update** button and one quiet notification. The button downloads the APK, checks its checksum, version, and signing key, and opens Android's installer. Android always asks before it installs, and the first time it asks to allow this app to install updates.

A build is newer when its number is higher. GitHub Actions sets that number to the workflow's run number, so run the Health bridge workflow by hand to publish an update. Change `versionName` in `app/build.gradle.kts` when the change is worth a new name. A release made before the version was in its tag is ignored. No token is sent to GitHub. A private repository would answer 404, and the app would say that GitHub did not answer.

## Notifications

Alerts, the morning todo reminder, tunnel warnings, and messages from agents show on the phone. Pick the kinds with the settings button on the dashboard's Alerts page. The app looks every 10 minutes, also while the phone sleeps, and every 30 seconds while it is open. There is no push service in between, so one can take 10 minutes to show while the app is closed. Android and Samsung can hold a closed app back for much longer. **Alerts while the app is closed** in the app's settings says whether they may, when the app last checked by itself, and has the button that allows it. The first screen warns when alerts may not arrive. Turn on **Alerts at once** on the same card to get them within seconds. An urgent one pops up on the screen. The others use the phone's normal notification sound. The lock screen follows the phone's own setting for private notifications.

**Alerts at once** keeps one connection to your own dashboard open. The phone asks `GET /api/v1/phone/live`, and the dashboard answers when a notification or a timer changes, or after 80 seconds. It is off until you turn it on. Android shows a quiet notification while it is on, and it uses more battery. It needs **Let it run in the background** as well, or a sleeping phone loses the connection. The look every 10 minutes goes on as a backup and starts the connection again if it stopped. The dashboard has to be updated first.

Swiping one away, or **Dismiss**, marks it read on the dashboard. One read on the dashboard leaves the phone at the next look. An urgent one that already went out through your ntfy server shows without a sound. A tap opens its page in the browser. The first look after an install shows only what comes later.

When the dashboard has not answered for 15 minutes and the phone is online, the phone says so once. **Dashboard not answering** in Android's notification settings for this app turns that off. A phone that sleeps checks less often, so it can take longer.

## Todos, shopping, and sharing

The two lists are the first 40 open todos and the first 40 things to buy. A line checked off leaves at once and is sent like every other tap. A new thing to buy goes on the first shopping list.

**Save to dashboard** is in Android's share menu for text, links, and one photo. Text becomes a note on the vault page **Shared from phone**, a todo, or things to buy, one for each line. A photo goes to that vault page, made smaller to 1,600 pixels on its longest side. It waits in the app's private storage until the dashboard has it. If the dashboard refuses something for good, a notification says what it was.

## Automations

The app shows only the automations picked for it. On the dashboard, open Automations, edit one, and tick **Show in the phone app**. The token on the phone can run those and no others.

**Automations** on the main screen opens their page. Each has a **Run** button and says how the last run went for 10 minutes. The widget asks what it does when you add it: one of the same automations, or the page. To change it later, hold the widget and pick its settings, where the Home screen offers that, or remove it and add it again.

An automation whose steps all say Just do it runs at one tap. One with a step that asks shows its steps and asks first, also from the widget. As with **Run** on the dashboard, its Only if is not checked.

A run is not saved for later like other taps. With no answer from the dashboard the app tries once more, then says that nothing ran, or that it does not know. A tap that Android held back for a minute is dropped. The dashboard has to be updated first.

## Location

Location is off until you pick how often under Settings → Location: about every 60, 30, or 15 minutes. Android asks twice, first for location and then to allow it all the time, which it needs because the app is closed most of the day. Each report is a position, its accuracy, and the time, sent only to your dashboard. With no signal the last 400 wait on the phone. Turning it off drops the ones that wait. An hourly report is slow for an arrival rule, so a Home Assistant person or tracker is better for those.

## Water, drinks, and timers

Water shows in the unit picked on the dashboard under Settings → Health. The app has no unit setting of its own and picks up a change at its next read. A new timer has a **Send to the voice pod** box, on by default. The quick timers always go to the pod.

AG1 is logged once a day. It and the first two coffees of a day are added to water, at the serving sizes set under Settings → Health. Later coffees are logged and add nothing.

A tap on a type in the bowel widget logs it now. In the app the same tap opens a form for the time, tags, and notes. **Undo** takes back the last drink, meal, pee, or bowel tap for 30 minutes. Older entries are changed on the dashboard, under Health → Bathroom and Health → Food log.

**I peed** saves the time now. **Log a meal** takes a few words, or one tap on something you ate before, and saves the time now. Nutrition is added on the dashboard. Both go through `/api/v1/phone`, so they need no new path in Cloudflare Access. Update the dashboard before the app: one from before migration 0114 refuses these taps, and the app says so in a notification.

From 2.8.0 each reading carries the name of the app that wrote it. The first sync after the update reads the last 30 days again for that.

A dashboard without the bowel log (before migration 0097) keeps those taps waiting on the phone, and water and timers still work.

Every tap shows at once and waits on the phone until the dashboard confirms it, so it works with no signal. A water tap carries its own id, and a retry is counted once. A start, pause, or stop that could not be sent for 10 minutes is dropped, because the timer may have changed since.

A timer started on the phone, or one the phone has already read, rings on time with the app closed. A timer started on the dashboard or the pod reaches the phone when the app is open (every 5 seconds), at the background read, which Android allows every 15 minutes at most, or within seconds when **Alerts at once** is on. While the phone rings, it asks the dashboard every 3 seconds, so a dismissal on the page or the pod silences it and removes the notification. That needs a connection, and Android 11 and older can hold the check back while the phone is idle. A short timer started elsewhere can finish before the phone hears of it. It still rings if the phone reads it within that timer's ring time.

The phone plays its own chime, bell, or beep. A sound uploaded to the dashboard plays as the chime. See **Alerts while the app is closed** in the app's settings if background reads stop.

## Cloudflare Access

Water, the bowel log, timers, notifications, and the lists, shares, and location use `/api/v1/health/water`, `/api/v1/health/bowel`, `/api/v1/timers`, `/api/v1/notifications`, and `/api/v1/phone`. Each needs the same treatment as the ingest path below, and has to include the paths under it. AG1 and coffee are under the water path.

If `POST /api/v1/health/ingest` sits behind Cloudflare Access, the phone cannot complete a browser login. The simplest fix is a Bypass policy for `/api/v1/health/ingest`. The ingest token still authenticates the request.

Alternatively, create an Access service token and paste the client id and secret into the optional fields in the app. Leave those fields blank when a Bypass policy is in place.

## Build and test

```bash
gradle testDebugUnitTest assembleRelease
```

It needs the Android SDK with platform 36 and build tools 36.0.0. The workflow runs both.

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
