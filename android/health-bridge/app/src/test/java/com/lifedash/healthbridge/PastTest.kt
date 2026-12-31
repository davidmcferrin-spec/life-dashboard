package com.lifedash.healthbridge

import android.app.Application
import android.view.View
import android.widget.Button
import android.widget.TextView
import androidx.health.connect.client.HealthConnectClient
import androidx.health.connect.client.HealthConnectFeatures
import androidx.health.connect.client.PermissionController
import androidx.health.connect.client.aggregate.AggregationResult
import androidx.health.connect.client.aggregate.AggregationResultGroupedByDuration
import androidx.health.connect.client.aggregate.AggregationResultGroupedByPeriod
import androidx.health.connect.client.permission.HealthPermission
import androidx.health.connect.client.records.HeartRateRecord
import androidx.health.connect.client.records.Record
import androidx.health.connect.client.records.SleepSessionRecord
import androidx.health.connect.client.records.StepsRecord
import androidx.health.connect.client.records.WeightRecord
import androidx.health.connect.client.records.metadata.Metadata
import androidx.health.connect.client.request.AggregateGroupByDurationRequest
import androidx.health.connect.client.request.AggregateGroupByPeriodRequest
import androidx.health.connect.client.request.ReadRecordsRequest
import androidx.health.connect.client.response.ReadRecordsResponse
import androidx.health.connect.client.testing.AggregationResult
import androidx.health.connect.client.testing.FakeHealthConnectClient
import androidx.health.connect.client.testing.FakePermissionController
import androidx.health.connect.client.units.Mass
import androidx.test.core.app.ApplicationProvider
import androidx.work.ListenableWorker
import androidx.work.WorkInfo
import androidx.work.WorkManager
import androidx.work.testing.TestListenableWorkerBuilder
import androidx.work.testing.WorkManagerTestInitHelper
import kotlinx.coroutines.runBlocking
import okhttp3.mockwebserver.Dispatcher
import okhttp3.mockwebserver.MockResponse
import okhttp3.mockwebserver.MockWebServer
import okhttp3.mockwebserver.RecordedRequest
import org.json.JSONObject
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.Robolectric
import org.robolectric.RobolectricTestRunner
import org.robolectric.annotation.Config
import java.time.Instant
import java.time.LocalDate
import java.time.LocalDateTime
import java.time.ZoneId

/** Loading older health data, with a pretend Health Connect and a pretend dashboard. */
@RunWith(RobolectricTestRunner::class)
@Config(sdk = [35])
class PastTest {
    private val app: Application = ApplicationProvider.getApplicationContext()
    private val state = PhoneState(app)
    private val zone = ZoneId.systemDefault()
    private val today = LocalDate.now()
    private val server = MockWebServer()
    private val posts = java.util.Collections.synchronizedList(mutableListOf<JSONObject>())
    private var status = 200
    private val health = Health()
    private val was = BridgeSync.open

    /** Steps on every day from firstStep on. Everything else is what was put in. */
    private inner class Health(val inner: FakeHealthConnectClient = FakeHealthConnectClient(permissionController = FakePermissionController(grantAll = false))) : HealthConnectClient by inner {
        var firstStep: LocalDate? = null
        val refuse = mutableSetOf<String>()
        val asked = mutableListOf<LocalDateTime>()
        var history = HealthConnectFeatures.FEATURE_STATUS_AVAILABLE
        var silent = false
        override val permissionController = object : PermissionController by inner.permissionController {
            override suspend fun getGrantedPermissions(): Set<String> = if (silent) throw IllegalStateException("no answer") else inner.permissionController.getGrantedPermissions()
        }
        override val features = object : HealthConnectFeatures {
            override fun getFeatureStatus(feature: Int) = history
        }

        override suspend fun <T : Record> readRecords(request: ReadRecordsRequest<T>): ReadRecordsResponse<T> {
            // The request keeps what it was asked with to itself.
            val text = request.javaClass.getDeclaredField("recordType").apply { isAccessible = true }.get(request).toString()
            if (refuse.any { text.contains(it) }) throw IllegalStateException("rate limited")
            return inner.readRecords(request)
        }

        override suspend fun aggregateGroupByDuration(request: AggregateGroupByDurationRequest) = emptyList<AggregationResultGroupedByDuration>()

        override suspend fun aggregateGroupByPeriod(request: AggregateGroupByPeriodRequest): List<AggregationResultGroupedByPeriod> {
            val filter = request.javaClass.getDeclaredField("timeRangeFilter").apply { isAccessible = true }.get(request)
            fun edge(name: String) = filter!!.javaClass.getDeclaredField(name).apply { isAccessible = true }.get(filter) as LocalDateTime
            asked += edge("localStartTime")
            val heart = HeartRateRecord.BPM_AVG in request.javaClass.getDeclaredField("metrics").apply { isAccessible = true }.get(request) as Set<*>
            return generateSequence(edge("localStartTime")) { it.plusDays(1) }.takeWhile { it < edge("localEndTime") }.map { day ->
                val steps = if (firstStep != null && day.toLocalDate() >= firstStep) 4000L else 0L
                val values: AggregationResult = if (heart) {
                    AggregationResult(metrics = mapOf(HeartRateRecord.BPM_AVG to 70L, HeartRateRecord.BPM_MIN to 50L, HeartRateRecord.BPM_MAX to 120L, HeartRateRecord.MEASUREMENTS_COUNT to 9000L))
                } else {
                    AggregationResult(metrics = mapOf(StepsRecord.COUNT_TOTAL to steps))
                }
                AggregationResultGroupedByPeriod(values, day, day.plusDays(1))
            }.toList()
        }
    }

    @Before
    fun start() {
        FakeKeyStore.install()
        WorkManagerTestInitHelper.initializeTestWorkManager(app)
        BridgeSync.open = { health }
        server.dispatcher = object : Dispatcher() {
            override fun dispatch(request: RecordedRequest): MockResponse {
                if (request.path != "/api/v1/health/ingest") return MockResponse().setBody("{}")
                val body = JSONObject(request.body.readUtf8())
                if (status != 200) return MockResponse().setResponseCode(status).setBody("{}")
                // As the server does: one impossible weight and the whole batch is refused.
                if (rows(body).any { it.optDouble("kg", 80.0) > 500 }) return MockResponse().setResponseCode(422).setBody("{}")
                posts += body
                return MockResponse().setBody(JSONObject().put("ok", true).put("counts", JSONObject()).put("rejected", 0).toString())
            }
        }
        server.start()
        SettingsStore(app).apply { baseUrl = "http://127.0.0.1:${server.port}"; token = "sample" }
        // Only https is taken from a person. The pretend server has none.
        BridgeSync.address = { it }
        (health.inner.permissionController as FakePermissionController).grantPermissions(
            listOf(StepsRecord::class, WeightRecord::class, SleepSessionRecord::class, HeartRateRecord::class).map { HealthPermission.getReadPermission(it) }.toSet()
                + HealthPermission.PERMISSION_READ_HEALTH_DATA_HISTORY + HealthPermission.PERMISSION_READ_HEALTH_DATA_IN_BACKGROUND,
        )
    }

    @After
    fun stop() {
        BridgeSync.open = was
        BridgeSync.address = SettingsStore::normalizedHttps
        server.shutdown()
    }

    private fun rows(body: JSONObject) = body.getJSONArray("records").let { all -> (0 until all.length()).map { all.getJSONObject(it) } }
    private fun sent(type: String) = posts.flatMap { rows(it) }.filter { it.getString("type") == type }
    private fun at(day: LocalDate): Instant = day.atTime(12, 0).atZone(zone).toInstant()

    private fun weight(day: LocalDate, kilograms: Double) = WeightRecord(at(day), zone.rules.getOffset(at(day)), Mass.kilograms(kilograms), Metadata.manualEntry(clientRecordId = "weight-$day"))
    private suspend fun weigh(day: LocalDate, kilograms: Double) = health.inner.insertRecords(listOf(weight(day, kilograms)))

    private suspend fun step(day: LocalDate) {
        val from = at(day)
        health.inner.insertRecords(listOf(StepsRecord(from, null, from.plusSeconds(60), null, 10, Metadata.manualEntry())))
    }

    private fun work(): ListenableWorker.Result = runBlocking { TestListenableWorkerBuilder<PastWorker>(app).build().doWork() }

    @Test
    fun itGoesBackMonthByMonthToTheFirstRecordAndOnlyAdds() = runBlocking {
        val first = today.minusYears(4)
        step(first)
        health.firstStep = first
        weigh(today.minusYears(2), 80.0)
        weigh(today.minusDays(3), 81.0)
        state.past = Past.start(today, null)
        assertEquals(ListenableWorker.Result.success(), work())
        assertEquals(Past.DONE, state.past.state)
        assertEquals(first, state.past.reached)
        assertEquals(100, state.past.percent())
        // Every day once, from the first one up to where the normal sync begins, and no empty days before it.
        val days = sent("steps").map { it.getString("id").removePrefix("steps-") }
        assertEquals(generateSequence(first) { it.plusDays(1) }.takeWhile { it <= today.minusDays(30) }.map { it.toString() }.toList(), days.sorted())
        assertEquals(1, sent("weight").size)
        assertTrue("A load of the past never clears a period.", posts.none { it.has("replace") })
        // The newest month goes first.
        assertTrue(health.asked.first() > health.asked.last())
    }

    @Test
    fun heartRateIsOneRowADay() = runBlocking {
        val day = today.minusDays(40)
        health.inner.insertRecords(listOf(HeartRateRecord(at(day), null, at(day).plusSeconds(60), null, listOf(HeartRateRecord.Sample(at(day), 70)), Metadata.manualEntry())))
        state.past = Past.start(today, null)
        work()
        val rows = sent("heart_rate")
        assertEquals(11, rows.size)
        // The server takes at most 5,000 as the number of samples.
        assertEquals(listOf(70, 50, 120, 5000), listOf("mean", "min", "max", "samples").map { rows[0].getInt(it) })
    }

    @Test
    fun oneImpossibleRecordIsLeftOutAndTheRestIsKept() = runBlocking {
        // The pretend client answers in the order things were put in, so the oldest goes first.
        health.inner.insertRecords((8L downTo 0L).map { weight(today.minusDays(40 + it), if (it == 4L) 900.0 else 80.0) })
        state.past = Past.start(today, null)
        work()
        assertEquals(8, sent("weight").size)
        assertEquals(listOf(Past.DONE, 1, 8), listOf(state.past.state, state.past.refused, state.past.sent))
    }

    @Test
    fun aDashboardThatIsDownKeepsThePlaceAndThenWaitsForThePerson() = runBlocking {
        weigh(today.minusDays(40), 80.0)
        state.past = Past.start(today, null)
        status = 502
        repeat(4) { assertEquals(ListenableWorker.Result.retry(), work()) }
        assertEquals(ListenableWorker.Result.success(), work())
        assertEquals(Past.PAUSED, state.past.state)
        assertEquals("Dashboard returned 502", state.past.why)
        status = 200
        PastWorker.start(app)
        work()
        assertEquals(Past.DONE, state.past.state)
        assertEquals(1, sent("weight").size)
    }

    @Test
    fun aKindThatKeepsFailingIsNamedAndTheOthersGoOn() = runBlocking {
        weigh(today.minusDays(40), 80.0)
        step(today.minusDays(400))
        health.firstStep = today.minusDays(400)
        state.past = Past.start(today, null)
        BridgeSync(app).older(state)
        health.refuse += "WeightRecord"
        repeat(4) { assertEquals(ListenableWorker.Result.retry(), work()) }
        work()
        assertEquals(listOf(Past.DONE, setOf("weight")), listOf(state.past.state, state.past.missed))
        assertEquals(371, sent("steps").size)
    }

    @Test
    fun nothingOlderSaysSo() {
        state.past = Past.start(today, null)
        work()
        val page = Robolectric.buildActivity(MainActivity::class.java).setup().get()
        assertEquals(app.getString(R.string.past_none), page.findViewById<TextView>(R.id.past_status).text.toString())
        assertEquals(View.GONE, page.findViewById<View>(R.id.past_bar).visibility)
    }

    @Test
    fun stopKeepsThePlaceAndAStepThatWasOnItsWayDoesNotUndoIt() = runBlocking {
        weigh(today.minusDays(100), 80.0)
        state.past = Past.start(today, null)
        BridgeSync(app).older(state)
        BridgeSync(app).older(state)
        val place = state.past.next
        PastWorker.stop(app)
        BridgeSync(app).older(state)
        assertEquals(listOf(Past.STOPPED, place), listOf(state.past.state, state.past.next))
        PastWorker.start(app)
        assertEquals(listOf(Past.RUNNING, place), listOf(state.past.state, state.past.next))
        assertFalse(WorkManager.getInstance(app).getWorkInfosForUniqueWork("health-past").get().all { it.state == WorkInfo.State.CANCELLED })
    }

    @Test
    fun anOldRecordThatChangesIsReadByItself() = runBlocking {
        BridgeSync(app).run()
        val old = today.minusYears(1)
        weigh(old, 77.0)
        posts.clear()
        BridgeSync(app).run()
        assertTrue("The normal sync stays with the last days.", posts.all { body -> body.optJSONArray("replace")?.let { all -> (0 until all.length()).all { all.getJSONObject(it).getString("start") > today.minusDays(3).toString() } } ?: true })
        assertEquals(listOf(Past.RUNNING, old), listOf(state.past.state, state.past.floor))
        work()
        assertEquals(1, sent("weight").size)
        assertEquals(Past.DONE, state.past.state)
    }

    @Test
    fun theButtonStartsItAndTheLogIsClosedUntilItIsAskedFor() {
        SettingsStore(app).remember("Synced 3 records.", """{"steps_day":2,"weight":1,"power":0}""", "Permissions: 4 of 35")
        val page = Robolectric.buildActivity(MainActivity::class.java).setup().get()
        val log = page.findViewById<TextView>(R.id.sync_log)
        assertFalse(page.findViewById<TextView>(R.id.status).text.contains("steps_day"))
        assertEquals(View.GONE, log.visibility)
        page.findViewById<Button>(R.id.sync_log_toggle).performClick()
        assertEquals(View.VISIBLE, log.visibility)
        assertEquals("Daily steps: 2\nWeight: 1\nPermissions: 4 of 35", log.text.toString())
        page.findViewById<Button>(R.id.sync_log_toggle).performClick()
        assertEquals(View.GONE, log.visibility)
        page.findViewById<Button>(R.id.past).performClick()
        assertEquals(Past.RUNNING, state.past.state)
        assertEquals(app.getString(R.string.stop), page.findViewById<Button>(R.id.past).text.toString())
        page.findViewById<Button>(R.id.past).performClick()
        assertEquals(Past.STOPPED, state.past.state)
    }

    @Test
    fun morePermissionIsAskedForOnlyWhenThePhoneHasIt() = runBlocking {
        val allowed = health.inner.permissionController as FakePermissionController
        assertTrue(BridgeSync.missingForPast(app).isEmpty())
        allowed.revokePermission(HealthPermission.PERMISSION_READ_HEALTH_DATA_HISTORY)
        assertEquals(setOf(HealthPermission.PERMISSION_READ_HEALTH_DATA_HISTORY), BridgeSync.missingForPast(app))
        health.history = HealthConnectFeatures.FEATURE_STATUS_UNAVAILABLE
        assertTrue(BridgeSync.missingForPast(app).isEmpty())
    }

    @Test
    fun aHealthConnectThatDoesNotAnswerLeavesTheScreenOpen() {
        health.silent = true
        val page = Robolectric.buildActivity(MainActivity::class.java).setup().get()
        assertFalse(page.isFinishing)
        assertFalse(runBlocking { BridgeSync.readsClosed(app) })
    }

    @Test
    fun thePlaceIsKeptAsText() {
        val past = Past(Past.RUNNING, today, today.minusMonths(3), mapOf("StepsRecord" to today.minusYears(9)), today.minusYears(2), 5, 1, setOf("weight"), 2, today.minusMonths(3), "x")
        assertEquals(past, Past.fromJson(JSONObject(past.toJson().toString())))
        assertEquals(Past(), Past.fromJson(JSONObject()))
        assertEquals(today.minusYears(2), past.from)
    }
}
