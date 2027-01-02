package com.lifedash.healthbridge

import android.Manifest
import android.app.Activity
import android.app.AlarmManager
import android.app.Application
import android.app.Notification
import android.app.NotificationManager
import android.appwidget.AppWidgetManager
import android.appwidget.AppWidgetProviderInfo
import android.content.ComponentName
import android.content.Intent
import android.view.View
import android.widget.Button
import android.widget.FrameLayout
import android.widget.LinearLayout
import android.widget.TextView
import androidx.appcompat.app.AlertDialog
import androidx.test.core.app.ApplicationProvider
import androidx.work.ListenableWorker
import androidx.work.WorkManager
import androidx.work.testing.TestListenableWorkerBuilder
import androidx.work.testing.WorkManagerTestInitHelper
import java.time.LocalDate
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.async
import kotlinx.coroutines.delay
import kotlinx.coroutines.runBlocking
import kotlinx.coroutines.withTimeout
import okhttp3.mockwebserver.Dispatcher
import okhttp3.mockwebserver.MockResponse
import okhttp3.mockwebserver.MockWebServer
import okhttp3.mockwebserver.RecordedRequest
import org.json.JSONArray
import org.json.JSONObject
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.Robolectric
import org.robolectric.RobolectricTestRunner
import org.robolectric.Shadows.shadowOf
import org.robolectric.annotation.Config
import org.robolectric.shadows.ShadowDialog

/** The app on a pretend phone, with a pretend dashboard on this machine. */
@RunWith(RobolectricTestRunner::class)
@Config(sdk = [35])
class PhoneTest {
    private val app: Application = ApplicationProvider.getApplicationContext()
    private val alarms get() = shadowOf(app.getSystemService(AlarmManager::class.java)).scheduledAlarms
    private val notes get() = app.getSystemService(NotificationManager::class.java).activeNotifications.toList()
    private val state get() = PhoneState(app)
    private val calls = java.util.Collections.synchronizedList(mutableListOf<String>())
    private var status = 200
    private var timers = JSONArray()
    private var total = 0
    private var unit = "oz"
    private var waterDelay = 0L
    private var notesStatus = 200
    private var newerStatus = 200
    private var bowel: Any = JSONObject.NULL
    private var coffees = 0
    private val sent = mutableListOf<JSONObject>()
    private var notifications = JSONArray()
    private var phoneStatus = 200
    private val open = linkedMapOf(1 to "Call", 2 to "Post")
    private var autos: JSONArray? = null
    private val pee = JSONObject().put("today", 2).put("last", "2030-01-01T09:00:00-06:00")
    private var ran = JSONObject().put("status", "done").put("ok", true).put("results", JSONArray())
    private var runFails = 0
    private val runs = java.util.Collections.synchronizedList(mutableListOf<JSONObject>())
    private val taps = java.util.Collections.synchronizedList(mutableListOf<JSONObject>())
    private val started = mutableListOf<JSONObject>()
    private val server = MockWebServer()

    @Before
    fun start() {
        FakeKeyStore.install()
        WorkManagerTestInitHelper.initializeTestWorkManager(app)
        shadowOf(app).grantPermissions(Manifest.permission.POST_NOTIFICATIONS)
        server.dispatcher = object : Dispatcher() {
            override fun dispatch(request: RecordedRequest): MockResponse {
                val path = request.path.orEmpty().removePrefix("/api/v1")
                calls += "${request.method} $path"
                val answer = when {
                    newerStatus != 200 && (path.startsWith("/health/bowel") || path.startsWith("/health/water/")) ->
                        return MockResponse().setResponseCode(newerStatus).setBody("{}")
                    path.startsWith("/phone") && phoneStatus != 200 ->
                        return MockResponse().setResponseCode(phoneStatus).setBody(JSONObject().put("error", "Too long.").toString())
                    path.startsWith("/phone/live") -> {
                        val mark = "m" + notifications.length()
                        val end = System.currentTimeMillis() + 3_000
                        while (path.endsWith("mark=m" + notifications.length()) && System.currentTimeMillis() < end) Thread.sleep(20)
                        JSONObject().put("mark", "m" + notifications.length()).put("changed", mark != "m" + notifications.length())
                    }
                    path == "/phone" -> JSONObject().put("today", "2030-01-01").put("shopping", JSONArray())
                        .put("todos", JSONArray(open.map { JSONObject().put("id", it.key).put("title", it.value).put("due", JSONObject.NULL) }))
                        .put("automations", autos).put("pee", pee)
                        .put("meals", JSONArray().put(JSONObject().put("id", 7).put("title", "Chicken bowl")))
                    path == "/phone/run" -> {
                        runs += JSONObject(request.body.readUtf8())
                        if (runs.size <= runFails) return MockResponse().setResponseCode(502).setBody("bad gateway")
                        JSONObject().put("ok", true).put("again", false).put("run", ran)
                    }
                    path.startsWith("/phone/") -> {
                        val body = JSONObject(request.body.readUtf8())
                        if (status == 200) {
                            taps += body
                            if (body.optString("kind") == "todo_done") if (body.getBoolean("done")) open.remove(body.getInt("id")) else open[body.getInt("id")] = "Call"
                        }
                        JSONObject().put("ok", true).put("again", false)
                    }
                    path == "/health/bowel/latest" -> JSONObject().put("last", bowel)
                    path == "/health/bowel/undo" -> JSONObject().put("removed", true).also { bowel = JSONObject.NULL }
                    path == "/health/bowel" -> {
                        val body = JSONObject(request.body.readUtf8())
                        sent += body
                        bowel = JSONObject().put("id", 5).put("bristol_type", body.getInt("bristol_type")).put("logged_at", body.getString("logged_at"))
                        JSONObject().put("entry", bowel)
                    }
                    path.startsWith("/health/water/drinks") -> {
                        val undo = path.endsWith("/undo")
                        if (!undo) sent += JSONObject(request.body.readUtf8())
                        coffees += if (undo) -1 else 1
                        total += if (undo) -200 else 200
                        water()
                    }
                    path == "/health/water" -> {
                        Thread.sleep(waterDelay)
                        if (status == 200 && request.method == "POST") total += JSONObject(request.body.readUtf8()).getInt("ml")
                        water()
                    }
                    request.method == "POST" && path == "/timers" -> {
                        started += JSONObject(request.body.readUtf8())
                        JSONObject().put("timer", JSONObject().put("id", 31))
                    }
                    path.startsWith("/notifications") -> {
                        if (notesStatus != 200) return MockResponse().setResponseCode(notesStatus).setBody("{}")
                        JSONObject().put("notifications", notifications).put("unread", notifications.length())
                    }
                    else -> JSONObject().put("server_now", System.currentTimeMillis()).put("timers", timers)
                }
                return MockResponse().setResponseCode(status).setBody(answer.toString())
            }
        }
        server.start()
        Updates.api = "http://127.0.0.1:${server.port}/releases"
        SettingsStore(app).apply {
            baseUrl = "http://127.0.0.1:${server.port}"
            token = "sample"
        }
    }

    private fun water() = JSONObject().put("date", LocalDate.now().toString()).put("total_ml", total).put("goal_ml", 2500).put("water_unit", unit)
        .put("drinks", JSONObject().put("ag1", JSONObject.NULL).put("coffees", coffees).put("ag1_ml", 200).put("coffee_ml", 200).put("coffees_that_count", 2))

    @After
    fun stop() = server.shutdown()

    private fun remote(id: Long, timerState: String, endsAt: Long? = null, finishedAt: Long? = null) = JSONObject()
        .put("id", id).put("external_id", JSONObject.NULL).put("name", "Tea").put("mode", "down").put("state", timerState)
        .put("duration_seconds", 300).put("started_at", JSONObject.NULL).put("ends_at", endsAt ?: JSONObject.NULL)
        .put("finished_at", finishedAt ?: JSONObject.NULL).put("remaining_seconds", 300).put("elapsed_seconds", 0)
        .put("sound", "bell").put("ring_seconds", 60).put("snooze_minutes", 5).put("ring_phone", true)

    private fun send(action: String, key: String, extra: String = "") = TimerReceiver().onReceive(
        app, Intent(action).putExtra(Alarms.KEY, key).putExtra(Alarms.ACTION, extra),
    )

    private fun note(id: Long, urgent: Boolean = false, read: Boolean = false, href: String = "/alerts") = JSONObject()
        .put("id", id).put("title", "Rack is warm").put("body", "Rack temperature is 31 °C, over 30 °C.").put("href", href)
        .put("urgent", urgent).put("read", read)

    @Test
    fun aNewNotificationShowsOnceAndLeavesWhenItIsReadElsewhere() = runBlocking {
        notifications = JSONArray().put(note(4))
        Dash.refresh(app)
        // The first read only sets the mark.
        assertEquals(0, notes.size)
        assertEquals(listOf(4L), state.notes.map { it.id })
        notifications = JSONArray().put(note(5, urgent = true)).put(note(4))
        Dash.refresh(app)
        assertEquals(listOf(5), notes.map { it.id })
        assertEquals("dash_urgent", notes.single().notification.channelId)
        // A timer sync leaves it alone, and a second read does not repeat it.
        Alarms.sync(app)
        assertEquals(1, notes.size)
        notes.single().let { app.getSystemService(NotificationManager::class.java).cancel(it.tag, it.id) }
        Dash.refresh(app)
        assertEquals(0, notes.size)
        notifications = JSONArray().put(note(6)).put(note(5, read = true))
        Dash.refresh(app)
        assertEquals(listOf(6), notes.map { it.id })
        notifications = JSONArray().put(note(6, read = true))
        Dash.refresh(app)
        assertEquals(0, notes.size)
        assertTrue(state.notes.isEmpty())
    }

    @Test
    fun dismissingOnThePhoneMarksItReadOnTheDashboard() = runBlocking {
        notifications = JSONArray().put(note(4, read = true))
        Dash.refresh(app)
        notifications = JSONArray().put(note(7)).put(note(4, read = true))
        Dash.refresh(app)
        NoteReceiver().onReceive(app, Intent(Notes.DISMISS).putExtra(Notes.ID, 7L))
        assertEquals(0, notes.size)
        assertTrue(state.notes.isEmpty())
        // The answer still has it as unread. It must not come back.
        Dash.refresh(app)
        assertTrue("POST /notifications/7/read" in calls)
        assertEquals(0, notes.size)
        assertEquals(0, state.outbox.size)
    }

    @Test
    fun anAutomationIsAnsweredFromItsNotification() = runBlocking {
        notifications = JSONArray().put(note(3, read = true))
        Dash.refresh(app)
        notifications = JSONArray().put(note(8, urgent = true).put("ask_id", 21)).put(note(7).put("ask_id", JSONObject.NULL)).put(note(9).put("ask_id", 22))
        Dash.refresh(app)
        fun buttons(id: Int) = notes.single { it.id == id }.notification.actions.map { it.title.toString() }
        assertEquals(listOf("Yes", "No"), buttons(8))
        assertEquals(listOf("Dismiss"), buttons(7))
        NoteReceiver().onReceive(app, Intent(Notes.YES).putExtra(Notes.ID, 8L))
        // A note that asks nothing cannot be answered.
        NoteReceiver().onReceive(app, Intent(Notes.YES).putExtra(Notes.ID, 7L))
        val list = Robolectric.buildActivity(MainActivity::class.java).setup().get().findViewById<LinearLayout>(R.id.notes)
        assertEquals(listOf("Dismiss" to View.GONE, "No" to View.VISIBLE).toSet(), (0 until list.childCount).map {
            list.getChildAt(it).run { findViewById<Button>(R.id.note_dismiss).text.toString() to findViewById<View>(R.id.note_yes).visibility }
        }.toSet())
        Dash.answer(app, 9, false)
        notifications = JSONArray().put(note(8, read = true)).put(note(7)).put(note(9, read = true))
        Dash.refresh(app)
        assertTrue("POST /phone/ask/21" in calls && "POST /phone/ask/22" in calls)
        assertEquals(listOf(true, false), taps.map { it.getBoolean("yes") })
        assertEquals(0, state.outbox.size)
        assertEquals(listOf(7L), state.notes.map { it.id })
    }

    @Test
    fun anOlderTokenKeepsTimersAndWaterWorking() = runBlocking {
        notesStatus = 403
        timers = JSONArray().put(remote(9, "idle"))
        Dash.readNote(app, 3)
        Dash.addWater(app, 250)
        assertEquals("", Dash.refresh(app))
        assertEquals(1, state.timers.size)
        assertEquals(250, total)
        assertEquals(0, state.outbox.size)
        assertTrue(state.notesRefused)
        notesStatus = 200
        Dash.refresh(app)
        assertEquals(false, state.notesRefused)
    }

    @Test
    fun itLooksAgainEveryTenMinutesAndOpensOnlyDashboardPages() {
        NoteReceiver().onReceive(app, Intent(Notes.CHECK))
        val next = alarms.single { shadowOf(it.operation).savedIntent.action == Notes.CHECK }
        assertTrue(next.triggerAtTime - System.currentTimeMillis() in 590_000..600_000)
        val note = Note(1, "a", "", "/alerts", false)
        assertEquals("https://dash.example/alerts", note.address("https://dash.example"))
        for (bad in listOf("//evil.example", "https://evil.example", "/\\evil.example", ".evil.example", "")) {
            assertEquals("https://dash.example", note.copy(href = bad).address("https://dash.example"))
        }
    }

    @Test
    fun theAppListsWhatIsUnreadAndDismissesIt() = runBlocking {
        notifications = JSONArray().put(note(4))
        Dash.refresh(app)
        val activity = Robolectric.buildActivity(MainActivity::class.java).setup().get()
        val list = activity.findViewById<LinearLayout>(R.id.notes)
        assertEquals(View.VISIBLE, activity.findViewById<View>(R.id.notes_card).visibility)
        assertEquals("Rack is warm", list.getChildAt(0).findViewById<TextView>(R.id.note_title).text)
        list.getChildAt(0).findViewById<Button>(R.id.note_dismiss).performClick()
        assertEquals(View.GONE, activity.findViewById<View>(R.id.notes_card).visibility)
    }

    @Test
    fun waterIsKeptWhileOfflineAndSentOnce() = runBlocking {
        status = 503
        Dash.addWater(app, 250)
        assertTrue(Dash.refresh(app).isNotBlank())
        assertEquals(250, state.waterToday())
        assertEquals(1, state.outbox.size)
        status = 200
        assertEquals("", Dash.refresh(app))
        Dash.refresh(app)
        assertEquals(250, total)
        assertEquals(250, state.waterToday())
        assertEquals(0, state.outbox.size)
    }

    @Test
    fun aCoffeeCountsAtOnceAndCanBeTakenBack() = runBlocking {
        Dash.refresh(app)
        Dash.addDrink(app, Drinks.COFFEE)
        assertEquals(listOf(200, 1), listOf(state.waterToday(), state.drinks().coffees))
        assertEquals("", Dash.refresh(app))
        assertEquals(listOf(200, 1, 0), listOf(state.waterToday(), state.drinks().coffees, state.outbox.size))
        assertEquals("coffee", sent.single().getString("kind"))
        Dash.undo(app)
        assertEquals(listOf(0, 0), listOf(state.waterToday(), state.drinks().coffees))
        Dash.refresh(app)
        assertEquals(listOf(0, 0, 0), listOf(state.waterToday(), state.drinks().coffees, state.outbox.size))
    }

    @Test
    fun ag1IsOnceADay() {
        Dash.addDrink(app, Drinks.AG1)
        Dash.addDrink(app, Drinks.AG1)
        assertEquals(1, state.outbox.size)
        assertTrue(Widgets.ag1(app, state.drinks()).startsWith("AG1 "))
    }

    @Test
    fun anOlderDashboardKeepsTheNewTapsAndStillTakesWater() = runBlocking {
        newerStatus = 404
        Dash.addBowel(app, 4)
        Dash.addWater(app, 250)
        assertTrue(Dash.refresh(app).startsWith("Update the dashboard"))
        assertEquals(250, total)
        assertEquals(1, state.outbox.size)
        newerStatus = 200
        assertEquals("", Dash.refresh(app))
        assertEquals(0, state.outbox.size)
        assertEquals(4, sent.single().getInt("bristol_type"))
    }

    @Test
    fun theBowelWidgetLogsInOneTapAndUndoes() = runBlocking {
        val none = Widgets.bowel(app).apply(app, FrameLayout(app))
        assertEquals("Tap a type to log it", none.findViewById<TextView>(R.id.bowel_last).text.toString())
        assertEquals(View.GONE, none.findViewById<View>(R.id.bowel_undo).visibility)
        BowelWidget().onReceive(app, Intent(Widgets.ADD_BOWEL).putExtra(Widgets.AMOUNT, 4L))
        BowelWidget().onReceive(app, Intent(Widgets.ADD_BOWEL).putExtra(Widgets.AMOUNT, 9L))
        val logged = Widgets.bowel(app).apply(app, FrameLayout(app))
        assertEquals("Type 4, just now", logged.findViewById<TextView>(R.id.bowel_last).text.toString())
        assertEquals(View.VISIBLE, logged.findViewById<View>(R.id.bowel_undo).visibility)
        Dash.refresh(app)
        assertEquals(1, sent.size)
        assertEquals(4, state.bowelLast()?.type)
        BowelWidget().onReceive(app, Intent(Widgets.UNDO))
        assertEquals(null, state.bowelLast())
        Dash.refresh(app)
        assertTrue(calls.contains("POST /health/bowel/undo"))
        assertEquals(null, state.bowelLast())
    }

    @Test
    fun theMainScreenLogsABowelMovementWithTagsAndNotes() = runBlocking {
        val activity = Robolectric.buildActivity(MainActivity::class.java).setup().get()
        activity.findViewById<View>(R.id.bowel_2).performClick()
        shadowOf(android.os.Looper.getMainLooper()).idle()
        val dialog = org.robolectric.shadows.ShadowDialog.getLatestDialog() as androidx.appcompat.app.AlertDialog
        dialog.findViewById<android.widget.CheckBox>(R.id.tag_strained)!!.isChecked = true
        dialog.findViewById<TextView>(R.id.bowel_notes)!!.text = "After lunch"
        dialog.getButton(android.content.DialogInterface.BUTTON_POSITIVE).performClick()
        shadowOf(android.os.Looper.getMainLooper()).idle()
        assertEquals("Type 2, just now", activity.findViewById<TextView>(R.id.bowel_last).text.toString())
        Dash.refresh(app)
        val entry = sent.single()
        assertEquals(listOf("2", "[\"strained\"]", "After lunch"), listOf("bristol_type", "tags", "notes").map { entry.get(it).toString() })
    }

    @Test
    fun thePeeWidgetLogsInOneTapAndUndoes() = runBlocking {
        PeeWidget().onReceive(app, Intent(Widgets.ADD_PEE))
        val logged = Widgets.pee(app).apply(app, FrameLayout(app))
        assertEquals("1 today, last just now", logged.findViewById<TextView>(R.id.pee_last).text.toString())
        assertEquals(View.VISIBLE, logged.findViewById<View>(R.id.pee_undo).visibility)
        Dash.refresh(app)
        val tap = taps.single()
        assertEquals("pee", tap.getString("kind"))
        assertTrue(java.time.Instant.parse(tap.getString("logged_at")).toEpochMilli() <= System.currentTimeMillis())
        PeeWidget().onReceive(app, Intent(Widgets.UNDO))
        Dash.refresh(app)
        assertEquals(listOf("undo", tap.getString("client_id")), listOf(taps.last().getString("kind"), taps.last().getString("tap")))
        assertEquals(0, state.outbox.size)
    }

    @Test
    fun aMealIsAFewWordsOrOneEatenBefore() = runBlocking {
        Dash.refresh(app)
        val activity = Robolectric.buildActivity(MainActivity::class.java).setup().get()
        fun dialog(): androidx.appcompat.app.AlertDialog {
            activity.findViewById<View>(R.id.meal_add).performClick()
            shadowOf(android.os.Looper.getMainLooper()).idle()
            return org.robolectric.shadows.ShadowDialog.getLatestDialog() as androidx.appcompat.app.AlertDialog
        }
        (dialog().findViewById<android.widget.LinearLayout>(R.id.meal_again)!!.getChildAt(0)).performClick()
        shadowOf(android.os.Looper.getMainLooper()).idle()
        assertTrue(activity.findViewById<TextView>(R.id.meal_last).text.startsWith("Chicken bowl, "))
        val typed = dialog()
        typed.findViewById<TextView>(R.id.meal_text)!!.text = "Two eggs"
        typed.getButton(android.content.DialogInterface.BUTTON_POSITIVE).performClick()
        shadowOf(android.os.Looper.getMainLooper()).idle()
        Dash.refresh(app)
        assertEquals(listOf(7, "Two eggs"), listOf(taps[0].getInt("id"), taps[1].getString("text")))
        assertEquals(listOf("meal", "meal"), taps.map { it.getString("kind") })
    }

    @Test
    fun theUnitComesFromTheDashboard() = runBlocking {
        unit = "l"
        Dash.addWater(app, 500)
        Dash.refresh(app)
        val water = Widgets.water(app).apply(app, FrameLayout(app))
        assertEquals("0.5 L", water.findViewById<TextView>(R.id.water_total).text.toString())
        unit = "" // An older dashboard does not say.
        Dash.refresh(app)
        assertEquals("l", state.waterUnit)
    }

    @Test
    fun slowWaterDoesNotMoveATimer() = runBlocking {
        waterDelay = 1_500
        val ends = System.currentTimeMillis() + 60_000
        timers.put(remote(7, "running", endsAt = ends))
        Dash.refresh(app)
        assertTrue(kotlin.math.abs(state.timers.single().endsAt!! - ends) < 500)
    }

    @Test
    fun aTimerGoesToThePodUnlessItIsLeftOut() = runBlocking {
        Dash.newTimer(app, "Eggs", 420, "chime", 5, false)
        Dash.newTimer(app, "Quiet", 60, "chime", 5, false, ringPod = false)
        Dash.refresh(app)
        assertEquals(listOf(true, false), started.map { it.getBoolean("ring_pod") })
        assertEquals(listOf(420, 60), started.map { it.getInt("remaining_seconds") })
    }

    @Test
    fun aRefusedTokenKeepsTheTapAndSaysWhatToDo() = runBlocking {
        status = 403
        Dash.addWater(app, 250)
        assertTrue(Dash.refresh(app).contains("Settings, Health"))
        assertEquals(1, state.outbox.size)
    }

    @Test
    fun aTimerFromTheDashboardRingsAndSnoozes() = runBlocking {
        val ends = System.currentTimeMillis() + 4_000
        timers.put(remote(7, "running", endsAt = ends))
        Dash.refresh(app)
        assertEquals(1, alarms.size)
        assertTrue(kotlin.math.abs(alarms.single().triggerAtMs - ends) < 500)
        Thread.sleep(4_600)
        send(Alarms.RING, "timer-7")
        val note = notes.single().notification
        assertEquals("Tea is done", note.extras.getString(Notification.EXTRA_TITLE))
        assertTrue(note.flags and Notification.FLAG_INSISTENT != 0)
        assertEquals(listOf("Snooze 5 minutes", "Dismiss"), note.actions.map { it.title.toString() })
        send(Alarms.ACT, "timer-7", "snooze")
        assertEquals(0, notes.size)
        assertEquals(DashTimer.RUNNING, state.timers.single().state)
        timers = JSONArray().put(remote(7, "running", endsAt = System.currentTimeMillis() + 300_000))
        Dash.refresh(app)
        assertTrue(calls.toString(), "POST /timers/7/snooze" in calls)
    }

    @Test
    fun dismissedElsewhereGoesQuietHere() = runBlocking {
        timers.put(remote(7, "done", finishedAt = System.currentTimeMillis() - 5_000))
        Dash.refresh(app)
        assertEquals(1, notes.size)
        Dash.refresh(app)
        assertEquals("One finish rings once", 1, notes.size)
        timers = JSONArray().put(remote(7, "idle"))
        Dash.refresh(app)
        assertEquals(0, notes.size)
    }

    @Test
    fun aRingFollowsTheDashboardUntilAnotherDeviceDismissesIt() = runBlocking {
        timers.put(remote(7, "done", finishedAt = System.currentTimeMillis() - 5_000))
        Dash.refresh(app)
        assertEquals(1, notes.size)
        val waiting = WorkManager.getInstance(app).getWorkInfosForUniqueWork("dash-ring").get()
        assertEquals("A ring starts the check", 1, waiting.size)
        val follow = async(Dispatchers.IO) { TestListenableWorkerBuilder<RingWorker>(app).build().doWork() }
        delay(1_000)
        assertEquals("Still ringing", 1, notes.size)
        // Removed, as a quick timer is when the page or the pod dismisses it.
        timers = JSONArray()
        assertEquals(ListenableWorker.Result.success(), withTimeout(10_000) { follow.await() })
        assertEquals(0, notes.size)
    }

    @Test
    fun theSoundStopsAndTheNotificationStays() = runBlocking {
        timers.put(remote(7, "done", finishedAt = System.currentTimeMillis() - 5_000))
        Dash.refresh(app)
        send(Alarms.SETTLE, "timer-7")
        assertEquals(0, notes.single().notification.flags and Notification.FLAG_INSISTENT)
    }

    @Test
    fun aTimerStartedOfflineIsStoppedOnTheDashboardToo() = runBlocking {
        Dash.newTimer(app, "Eggs", 420, "chime", 5, false)
        assertEquals(1, alarms.size)
        Dash.act(app, state.timers.single().key, "stop")
        assertEquals(0, state.timers.size)
        assertEquals(0, alarms.size)
        Dash.refresh(app)
        assertEquals(listOf("POST /timers", "POST /timers/31/stop"), calls.filter { it.startsWith("POST") })
    }

    @Test
    fun widgetsShowTheStateAndTheirButtonsWork() {
        Dash.addWater(app, 500)
        state.saveWater(JSONObject().put("date", LocalDate.now().toString()).put("total_ml", 0).put("goal_ml", 2500).put("water_unit", "ml"))
        val water = Widgets.water(app).apply(app, FrameLayout(app))
        assertEquals("500 ml", water.findViewById<TextView>(R.id.water_total).text.toString())
        WaterWidget().onReceive(app, Intent(Widgets.ADD_WATER).putExtra(Widgets.AMOUNT, 250L))
        assertEquals(750, state.waterToday())

        val empty = Widgets.timer(app).apply(app, FrameLayout(app))
        assertEquals(View.VISIBLE, empty.findViewById<View>(R.id.timer_quick).visibility)
        TimerWidget().onReceive(app, Intent(Widgets.QUICK_TIMER).putExtra(Widgets.AMOUNT, 10L))
        val busy = Widgets.timer(app).apply(app, FrameLayout(app))
        assertEquals("10 minute timer", busy.findViewById<TextView>(R.id.timer_name).text.toString())
        assertEquals(View.GONE, busy.findViewById<View>(R.id.timer_quick).visibility)
        TimerWidget().onReceive(app, Intent(Widgets.TIMER_ACT).putExtra(Alarms.KEY, state.timers.single().key).putExtra(Alarms.ACTION, "pause"))
        val held = Widgets.timer(app).apply(app, FrameLayout(app))
        assertEquals("10:00", held.findViewById<TextView>(R.id.timer_clock).text.toString())
    }

    @Test
    fun theMainScreenLogsWaterAndStartsATimer() {
        val activity = Robolectric.buildActivity(MainActivity::class.java).setup().get()
        assertEquals(View.GONE, activity.findViewById<View>(R.id.setup_card).visibility)
        activity.findViewById<Button>(R.id.water_small).performClick()
        assertTrue(state.waterToday() > 0)
        activity.findViewById<Button>(R.id.quick_break).performClick()
        val row = activity.findViewById<LinearLayout>(R.id.timers).getChildAt(0)
        assertEquals("Break", row.findViewById<TextView>(R.id.name).text.toString())
        assertEquals("Pause", row.findViewById<Button>(R.id.main_action).text.toString())
    }

    @Test
    fun settingsRefuseAPlainHttpAddress() {
        val activity = Robolectric.buildActivity(SettingsActivity::class.java).setup().get()
        activity.findViewById<TextView>(R.id.base_url).text = "http://example.com"
        activity.findViewById<View>(R.id.save).performClick()
        assertTrue(SettingsStore(app).baseUrl.startsWith("http://127.0.0.1"))
    }

    @Test
    fun aCheckedTodoLeavesAtOnceAndCanBePutBack() = runBlocking {
        Dash.refresh(app)
        val activity = Robolectric.buildActivity(MainActivity::class.java).setup().get()
        val list = activity.findViewById<LinearLayout>(R.id.lines)
        assertEquals(View.VISIBLE, activity.findViewById<View>(R.id.list_card).visibility)
        assertEquals(2, list.childCount)
        list.getChildAt(0).findViewById<View>(R.id.line_check).performClick()
        assertEquals(1, list.childCount)
        Dash.refresh(app)
        assertEquals(setOf(2), open.keys)
        activity.findViewById<View>(R.id.list_undo).performClick()
        assertEquals("Call", state.lines(Lists.TODO).first().title)
        Dash.refresh(app)
        assertEquals(setOf(1, 2), open.keys)
        assertEquals(listOf("todo_done", "todo_done"), taps.map { it.getString("kind") })
        assertTrue(taps.all { it.getString("client_id").length == 36 })
    }

    @Test
    fun theListWidgetShowsChecksAndSwitches() = runBlocking {
        val unread = ListWidget.draw(app).apply(app, FrameLayout(app))
        assertEquals(app.getString(R.string.list_unread), unread.findViewById<TextView>(R.id.list_empty).text.toString())
        Dash.refresh(app)
        val rows = ListRows(app).apply { onDataSetChanged() }
        assertEquals(2, rows.count)
        assertEquals("Call", rows.getViewAt(0).apply(app, FrameLayout(app)).findViewById<TextView>(R.id.line_title).text.toString())
        // The list got shorter while it was drawn.
        rows.getViewAt(9).apply(app, FrameLayout(app))
        ListWidget().onReceive(app, Intent(ListWidget.CHECK).putExtra(ListWidget.WHICH, Lists.TODO).putExtra(Widgets.AMOUNT, 1L))
        ListWidget().onReceive(app, Intent(ListWidget.CHECK).putExtra(ListWidget.WHICH, Lists.TODO).putExtra(Widgets.AMOUNT, 77L))
        assertEquals(listOf("Post"), state.lines(Lists.TODO).map { it.title })
        val shown = ListWidget.draw(app).apply(app, FrameLayout(app))
        assertEquals("Todos 1", shown.findViewById<TextView>(R.id.list_todos).text.toString())
        assertEquals(View.VISIBLE, shown.findViewById<View>(R.id.list_undo).visibility)
        ListWidget().onReceive(app, Intent(ListWidget.UNDO))
        assertEquals(2, state.lines(Lists.TODO).size)
        ListWidget().onReceive(app, Intent(ListWidget.SHOW).putExtra(ListWidget.WHICH, Lists.SHOPPING))
        assertEquals(Lists.SHOPPING, state.listShown)
    }

    @Test
    fun theWidgetsPlusOpensTheFormForItsList() {
        val add = Intent(MainActivity.ADD).putExtra(ListWidget.WHICH, Lists.SHOPPING)
        Robolectric.buildActivity(MainActivity::class.java, add).setup()
        shadowOf(android.os.Looper.getMainLooper()).idle()
        val dialog = org.robolectric.shadows.ShadowDialog.getLatestDialog() as androidx.appcompat.app.AlertDialog
        dialog.findViewById<TextView>(R.id.line_text)!!.text = "Eggs"
        dialog.getButton(android.content.DialogInterface.BUTTON_POSITIVE).performClick()
        assertEquals(listOf("Eggs"), state.lines(Lists.SHOPPING).map { it.title })
    }

    @Test
    fun sharedTextBecomesATodoOrThingsToBuyOrANote() = runBlocking {
        fun share(button: Int, text: String) = Robolectric.buildActivity(
            ShareActivity::class.java, Intent(Intent.ACTION_SEND).setType("text/plain").putExtra(Intent.EXTRA_TEXT, text),
        ).setup().get().let {
            it.findViewById<View>(button).performClick()
            shadowOf(android.os.Looper.getMainLooper()).idle()
            assertTrue(it.isFinishing)
        }
        share(R.id.share_todo, "Read https://example.com")
        share(R.id.share_shopping, "milk\neggs")
        share(R.id.share_note, "A thought")
        assertEquals("", Dash.refresh(app))
        assertEquals(listOf("todo", "shopping", "shopping", "note"), taps.map { it.getString("kind") })
        assertEquals("A thought", taps.last().getString("text"))
    }

    @Test
    fun aSharedPhotoWaitsAsAFileAndLeavesOnceSent() = runBlocking {
        java.io.File(Dash.photos(app), "sample.jpg").writeBytes(byteArrayOf(1, 2, 3))
        status = 503
        Dash.share(app, "", "sample.jpg")
        Dash.refresh(app)
        assertEquals(1, Dash.photos(app).list()!!.size)
        status = 200
        Dash.refresh(app)
        assertEquals("AQID", taps.single().getString("content_base64"))
        assertEquals(0, Dash.photos(app).list()!!.size)
    }

    @Test
    fun aShareNeverReadsAFilePathOrThisAppsOwnFiles() {
        for (bad in listOf("file:///data/data/com.lifedash.healthbridge/shared_prefs/health_bridge.xml", "content://com.lifedash.healthbridge.updates/updates/x")) {
            val intent = Intent(Intent.ACTION_SEND).setType("image/png").putExtra(Intent.EXTRA_STREAM, android.net.Uri.parse(bad))
            val activity = Robolectric.buildActivity(ShareActivity::class.java, intent).setup().get()
            for (turn in 1..50) {
                shadowOf(android.os.Looper.getMainLooper()).idle()
                if (activity.findViewById<View>(R.id.share_problem).visibility == View.VISIBLE) break
                Thread.sleep(20)
            }
            assertEquals(View.VISIBLE, activity.findViewById<View>(R.id.share_problem).visibility)
            assertEquals(false, activity.findViewById<View>(R.id.share_note).isEnabled)
        }
    }

    @Test
    fun aRefusedAddIsToldAndOneWithNoWayInIsKept() = runBlocking {
        phoneStatus = 404
        Dash.addLine(app, Lists.TODO, "Mow")
        Dash.addLine(app, Lists.TODO, "Rake")
        assertTrue(Dash.refresh(app).startsWith("Update the dashboard"))
        assertEquals(2, state.outbox.size)
        // The second would hear the same, so it is not asked.
        assertEquals(1, calls.count { it == "POST /phone/tap" })
        phoneStatus = 422
        Dash.refresh(app)
        assertEquals(0, state.outbox.size)
        assertEquals("The dashboard did not take this", notes.single().notification.extras.getString(Notification.EXTRA_TITLE))
    }

    @Test
    fun placesAreSentTogetherWithTheTimeTheyWereSeen() = runBlocking {
        phoneStatus = 503
        Dash.addPlace(app, Where.point(10.5, 20.5, 12.4f, 0))
        Dash.addPlace(app, Where.point(10.6, 20.6, 0f, 3_600_000))
        Dash.refresh(app)
        phoneStatus = 200
        Dash.refresh(app)
        val points = taps.single().getJSONArray("points")
        assertEquals(2, points.length())
        assertEquals("1970-01-01T01:00:00Z", points.getJSONObject(1).getString("at"))
        assertEquals(12, points.getJSONObject(0).getInt("accuracy_m"))
        assertEquals(0, state.outbox.size)
    }

    @Test
    fun locationIsOffUntilItIsPickedAndAllowed() = runBlocking {
        val manager = app.getSystemService(android.location.LocationManager::class.java)
        shadowOf(manager).setProviderEnabled(android.location.LocationManager.NETWORK_PROVIDER, true)
        shadowOf(manager).simulateLocation(
            android.location.Location(android.location.LocationManager.NETWORK_PROVIDER).apply {
                latitude = 10.5
                longitude = 20.5
                accuracy = 30f
                time = System.currentTimeMillis()
                elapsedRealtimeNanos = android.os.SystemClock.elapsedRealtimeNanos()
            },
        )
        suspend fun work() = TestListenableWorkerBuilder<WhereWorker>(app).build().doWork()
        work()
        assertEquals(0, state.outbox.size)
        state.whereEvery = 60
        work()
        assertEquals(0, state.outbox.size)
        shadowOf(app).grantPermissions(Manifest.permission.ACCESS_COARSE_LOCATION, Manifest.permission.ACCESS_BACKGROUND_LOCATION)
        val looking = async(Dispatchers.Default) { work() }
        withTimeout(20_000) {
            while (looking.isActive) {
                shadowOf(android.os.Looper.getMainLooper()).idle()
                delay(20)
            }
        }
        assertEquals(10.5, state.outbox.places().single().getJSONObject("point").getDouble("latitude"), 0.0)
        Dash.forgetPlaces(app)
        assertEquals(0, state.outbox.size)
    }

    @Test
    fun aPushedAlertIsQuiet() = runBlocking {
        notifications = JSONArray().put(note(4, read = true))
        Dash.refresh(app)
        notifications = JSONArray().put(note(5, urgent = true).put("pushed", true))
        Dash.refresh(app)
        assertEquals("dash_quiet", notes.single().notification.channelId)
    }

    @Test
    fun aDashboardThatStopsAnsweringIsToldOnceUntilItIsBack() = runBlocking {
        val manager = app.getSystemService(android.net.ConnectivityManager::class.java)
        val online = org.robolectric.shadows.ShadowNetworkCapabilities.newInstance()
        shadowOf(online).addCapability(android.net.NetworkCapabilities.NET_CAPABILITY_VALIDATED)
        status = 502
        Dash.refresh(app)
        // This phone was offline, so it says nothing about the dashboard.
        assertEquals(Silence.NONE, state.silence)
        shadowOf(manager).setNetworkCapabilities(manager.activeNetwork, online)
        Dash.refresh(app)
        val now = System.currentTimeMillis()
        state.silence = Silence(now - 16 * 60_000, now - 60_000, 2, false)
        Dash.refresh(app)
        assertEquals("dash_silent", notes.single().notification.channelId)
        app.getSystemService(NotificationManager::class.java).cancelAll()
        Dash.refresh(app)
        assertEquals(0, notes.size)
        status = 200
        Dash.refresh(app)
        assertEquals(Silence.NONE, state.silence)
    }

    @Test
    fun aCheckThatDidNotRunIsNoticedAndARestartIsNotOne() {
        val state = PhoneState(app)
        val power = shadowOf(app.getSystemService(android.os.PowerManager::class.java))
        assertEquals(Awake.SAVING, Notes.awake(app))
        power.setIgnoringBatteryOptimizations(app.packageName, true)
        Notes.arm(app)
        assertEquals(Awake.FREE, Notes.awake(app))
        state.checkDue = System.currentTimeMillis() - 40 * 60_000
        BootReceiver().onReceive(app, Intent(Intent.ACTION_BOOT_COMPLETED))
        assertEquals(Awake.FREE, Notes.awake(app))
        state.checkDue = System.currentTimeMillis() - 40 * 60_000
        NoteReceiver().onReceive(app, Intent(Notes.CHECK))
        assertEquals(Awake.HELD, Notes.awake(app))
        assertTrue(state.checkRan > 0 && state.checkDue > System.currentTimeMillis())
    }

    private fun soon(what: () -> Boolean): Boolean {
        val end = System.currentTimeMillis() + 10_000
        while (!what() && System.currentTimeMillis() < end) Thread.sleep(20)
        return what()
    }

    @Test
    fun anAlertArrivesOverTheOpenConnection() {
        Live.start(app)
        assertNull(shadowOf(app).nextStartedService)
        state.saveNotes(emptyList(), 0)
        state.live = true
        Live.start(app)
        assertEquals(LiveService::class.java.name, shadowOf(app).nextStartedService.component?.className)
        val service = Robolectric.buildService(LiveService::class.java).create().startCommand(0, 1)
        try {
            assertTrue(soon { calls.any { it == "GET /phone/live?mark=m0" } })
            assertEquals(Live.Link.OPEN, Live.link)
            assertTrue(notes.none { it.tag == Notes.TAG })
            notifications = JSONArray().put(
                JSONObject().put("id", 4).put("title", "Garage is open").put("body", "").put("href", "/alerts").put("urgent", true).put("read", false),
            )
            assertTrue(soon { notes.any { it.tag == Notes.TAG && it.id == 4 } })
            assertTrue(notes.any { it.id == LiveService.NOTE && it.tag == null })
        } finally {
            service.destroy()
        }
        assertEquals(Live.Link.WAITING, Live.link)
    }

    @Test
    fun anOlderDashboardIsNotAskedAgainAndAgain() {
        phoneStatus = 404
        state.live = true
        val service = Robolectric.buildService(LiveService::class.java).create().startCommand(0, 1)
        try {
            assertTrue(soon { Live.link == Live.Link.OLD })
            Thread.sleep(300)
            assertTrue(calls.count { it.startsWith("GET /phone/live") } <= 2)
        } finally {
            service.destroy()
        }
    }

    private fun auto(id: Long, name: String, asks: Boolean) =
        JSONObject().put("id", id).put("name", name).put("does", JSONArray().put("unlock Front door")).put("asks", asks)

    /** A new widget, with this picked in the page that Android opens for it. */
    private fun widget(label: String): Int {
        val manager = AppWidgetManager.getInstance(app)
        val id = shadowOf(manager).createWidget(AutoWidget::class.java, R.layout.widget_auto)
        shadowOf(manager).addBoundWidget(id, AppWidgetProviderInfo().apply { provider = ComponentName(app, AutoWidget::class.java) })
        val page = Robolectric.buildActivity(PickActivity::class.java, Intent().putExtra(AppWidgetManager.EXTRA_APPWIDGET_ID, id)).setup().get()
        val list = page.findViewById<LinearLayout>(R.id.picks)
        (0 until list.childCount).map { list.getChildAt(it) as Button }.first { it.text.toString() == label }.performClick()
        assertTrue(page.isFinishing)
        assertEquals(Activity.RESULT_OK, shadowOf(page).resultCode)
        return id
    }

    private fun shown(widget: Int): View = AutoWidget.draw(app, widget).apply(app, FrameLayout(app))

    private fun words(widget: Int, id: Int) = shown(widget).findViewById<TextView>(id).text.toString()

    @Test
    fun aWidgetRunsWhatWasPickedForItAndSaysHowItWent() = runBlocking {
        autos = JSONArray().put(auto(3, "Porch", false)).put(auto(4, "Door", true))
        Dash.refresh(app)
        val porch = widget("Porch")
        assertEquals("Porch", words(porch, R.id.auto_name))
        runFails = 1
        val tap = Intent(AutoWidget.RUN).putExtra(AppWidgetManager.EXTRA_APPWIDGET_ID, porch)
        AutoWidget().onReceive(app, tap)
        // A second tap while it runs is the same press.
        AutoWidget().onReceive(app, tap)
        assertTrue(soon { state.run(3)?.state == AutoRun.DONE })
        assertEquals("Done", words(porch, R.id.auto_said))
        // The dashboard lost the first try. The second carries the same id, so it cannot run twice.
        assertEquals(2, runs.size)
        assertEquals(runs[0].getString("client_id"), runs[1].getString("client_id"))
        assertEquals(listOf(3L, false), listOf(runs[0].getLong("id"), runs[0].getBoolean("sure")))

        // One that asks never runs from a tap alone. It opens the page for it.
        val door = widget("Door")
        AutoWidget().onReceive(app, Intent(AutoWidget.RUN).putExtra(AppWidgetManager.EXTRA_APPWIDGET_ID, door))
        assertNull(state.run(4))
        shown(door).performClick()
        val opened = shadowOf(app).nextStartedActivity
        assertEquals(listOf(AutomationsActivity::class.java.name, 4L), listOf(opened.component?.className, opened.getLongExtra(AutomationsActivity.ASK, 0)))

        // Taken off the phone on the dashboard: the widget says so and offers another.
        autos = JSONArray().put(auto(4, "Door", true))
        Dash.refresh(app)
        assertEquals(listOf("Porch", "Pick one"), listOf(words(porch, R.id.auto_name), words(porch, R.id.auto_said)))
        AutoWidget().onReceive(app, tap)
        assertEquals(2, runs.size)
        AutoWidget().onDeleted(app, intArrayOf(porch))
        assertNull(state.picked(porch))
    }

    @Test
    fun thePageAsksBeforeItRunsOneThatAsks() = runBlocking {
        autos = JSONArray().put(auto(4, "Door", true))
        ran = JSONObject().put("status", "failed").put("results", JSONArray().put(JSONObject().put("ok", false).put("error", "The lock is jammed.")))
        Dash.refresh(app)
        val page = Robolectric.buildActivity(AutomationsActivity::class.java).setup().get()
        page.findViewById<Button>(R.id.auto_button).performClick()
        assertEquals(0, runs.size)
        (ShadowDialog.getLatestDialog() as AlertDialog).getButton(AlertDialog.BUTTON_POSITIVE).performClick()
        shadowOf(android.os.Looper.getMainLooper()).idle()
        assertTrue(soon { state.run(4)?.state == AutoRun.FAILED })
        assertEquals(listOf(1, true, "The lock is jammed."), listOf(runs.size, runs[0].getBoolean("sure"), state.run(4)?.said))
        page.finish()
    }

    @Test
    fun aTapThatCouldNotGoOutIsDroppedAndSaysSo() = runBlocking {
        autos = JSONArray().put(auto(3, "Porch", false))
        Dash.refresh(app)
        server.shutdown()
        RunWorker.start(app, Auto(3, "Porch", emptyList(), false), sure = false, widget = true)
        assertTrue(soon { state.run(3)?.state == AutoRun.FAILED })
        assertEquals("The dashboard did not answer, so nothing ran.", state.run(3)?.said)
        assertEquals(0, state.outbox.size)
        assertTrue(soon { notes.any { it.notification.extras.getString(Notification.EXTRA_TITLE) == "Porch did not run as it should" } })
    }

    @Test
    fun anOlderDashboardLeavesTheAutomationsOut() = runBlocking {
        Dash.refresh(app)
        assertNull(state.automations)
        val page = Robolectric.buildActivity(MainActivity::class.java).setup().get()
        assertEquals(View.GONE, page.findViewById<View>(R.id.open_automations).visibility)
        page.finish()
    }
}
