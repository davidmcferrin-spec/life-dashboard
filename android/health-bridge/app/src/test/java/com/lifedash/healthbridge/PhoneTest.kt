package com.lifedash.healthbridge

import android.Manifest
import android.app.AlarmManager
import android.app.Application
import android.app.Notification
import android.app.NotificationManager
import android.content.Intent
import android.view.View
import android.widget.Button
import android.widget.FrameLayout
import android.widget.LinearLayout
import android.widget.TextView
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
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.Robolectric
import org.robolectric.RobolectricTestRunner
import org.robolectric.Shadows.shadowOf
import org.robolectric.annotation.Config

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
    private var notifications = JSONArray()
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
                    path == "/health/water" -> {
                        Thread.sleep(waterDelay)
                        if (status == 200 && request.method == "POST") total += JSONObject(request.body.readUtf8()).getInt("ml")
                        JSONObject().put("date", LocalDate.now().toString()).put("total_ml", total).put("goal_ml", 2500).put("water_unit", unit)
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
        val ends = System.currentTimeMillis() + 1_000
        timers.put(remote(7, "running", endsAt = ends))
        Dash.refresh(app)
        assertEquals(1, alarms.size)
        assertTrue(kotlin.math.abs(alarms.single().triggerAtMs - ends) < 500)
        Thread.sleep(1_600)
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
}
