package com.lifedash.healthbridge

import android.content.Context
import android.os.RemoteException
import androidx.health.connect.client.HealthConnectClient
import androidx.health.connect.client.HealthConnectFeatures
import androidx.health.connect.client.changes.DeletionChange
import androidx.health.connect.client.changes.UpsertionChange
import androidx.health.connect.client.feature.ExperimentalMindfulnessSessionApi
import androidx.health.connect.client.permission.HealthPermission
import androidx.health.connect.client.records.ActiveCaloriesBurnedRecord
import androidx.health.connect.client.records.BasalBodyTemperatureRecord
import androidx.health.connect.client.records.BasalMetabolicRateRecord
import androidx.health.connect.client.records.BloodGlucoseRecord
import androidx.health.connect.client.records.BloodPressureRecord
import androidx.health.connect.client.records.BodyFatRecord
import androidx.health.connect.client.records.BodyTemperatureRecord
import androidx.health.connect.client.records.BodyWaterMassRecord
import androidx.health.connect.client.records.BoneMassRecord
import androidx.health.connect.client.records.CyclingPedalingCadenceRecord
import androidx.health.connect.client.records.DistanceRecord
import androidx.health.connect.client.records.ElevationGainedRecord
import androidx.health.connect.client.records.ExerciseSessionRecord
import androidx.health.connect.client.records.FloorsClimbedRecord
import androidx.health.connect.client.records.HeartRateRecord
import androidx.health.connect.client.records.HeartRateVariabilityRmssdRecord
import androidx.health.connect.client.records.HeightRecord
import androidx.health.connect.client.records.HydrationRecord
import androidx.health.connect.client.records.LeanBodyMassRecord
import androidx.health.connect.client.records.MindfulnessSessionRecord
import androidx.health.connect.client.records.NutritionRecord
import androidx.health.connect.client.records.OxygenSaturationRecord
import androidx.health.connect.client.records.PlannedExerciseSessionRecord
import androidx.health.connect.client.records.PowerRecord
import androidx.health.connect.client.records.Record
import androidx.health.connect.client.records.RespiratoryRateRecord
import androidx.health.connect.client.records.RestingHeartRateRecord
import androidx.health.connect.client.records.SkinTemperatureRecord
import androidx.health.connect.client.records.SleepSessionRecord
import androidx.health.connect.client.records.SpeedRecord
import androidx.health.connect.client.records.StepsCadenceRecord
import androidx.health.connect.client.records.StepsRecord
import androidx.health.connect.client.records.TotalCaloriesBurnedRecord
import androidx.health.connect.client.records.Vo2MaxRecord
import androidx.health.connect.client.records.WeightRecord
import androidx.health.connect.client.records.WheelchairPushesRecord
import androidx.health.connect.client.units.Energy
import androidx.health.connect.client.units.Length
import androidx.health.connect.client.units.Mass
import androidx.health.connect.client.request.AggregateGroupByDurationRequest
import androidx.health.connect.client.request.AggregateGroupByPeriodRequest
import androidx.health.connect.client.request.ChangesTokenRequest
import androidx.health.connect.client.request.ReadRecordsRequest
import androidx.health.connect.client.time.TimeRangeFilter
import kotlinx.coroutines.CancellationException
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.withContext
import org.json.JSONArray
import org.json.JSONException
import org.json.JSONObject
import java.io.IOException
import java.net.HttpURLConnection
import java.net.MalformedURLException
import java.net.URI
import java.net.URISyntaxException
import java.net.URL
import java.time.Duration
import java.time.Instant
import java.time.LocalDate
import java.time.Period
import java.time.ZoneId
import java.time.format.DateTimeFormatter
import kotlin.reflect.KClass

@OptIn(ExperimentalMindfulnessSessionApi::class)
class BridgeSync(private val context: Context) {
    private val store = SettingsStore(context)
    private val zone = ZoneId.systemDefault()

    /** Something the person has to set first. */
    private class NotReady(message: String) : IllegalStateException(message)

    private class Refused(val code: Int) : IllegalStateException("Dashboard returned $code")

    private class Link(val base: String, val token: String, val client: HealthConnectClient, val granted: Set<String>, val types: Set<KClass<out Record>>)

    private suspend fun link(): Link {
        val base = address(store.baseUrl) ?: throw NotReady("The dashboard URL must be https.")
        val token = store.token
        if (token.isBlank()) throw NotReady("Set an ingest token first.")
        val client = open(context) ?: throw NotReady("Health Connect is not available on this phone.")
        val granted = client.permissionController.getGrantedPermissions()
        val types = readableTypes(client, granted)
        if (types.isEmpty()) throw NotReady("Grant Health Connect read permission first.")
        return Link(base, token, client, granted, types)
    }

    suspend fun run() {
        val link = try {
            link()
        } catch (error: NotReady) {
            store.remember(error.message.orEmpty(), "")
            return
        }
        val base = link.base
        val token = link.token
        val client = link.client
        val granted = link.granted
        val types = link.types
        val today = LocalDate.now(zone)
        // A new word in front reads the last 30 days again, once. "apps" sends the app behind each reading that was sent without it.
        val typeKey = "apps," + types.map { it.simpleName ?: it.toString() }.sorted().joinToString(",")
        val saved = if (store.changesTypes == typeKey) store.changesToken else null
        val days: Set<LocalDate>
        val nextToken: String
        if (saved == null) {
            nextToken = changesToken(client, types)
            days = (0L until Past.RECENT).map { today.minusDays(it) }.toSet()
        } else {
            val changed = dirtyDays(client, saved)
            if (changed == null) {
                nextToken = changesToken(client, types)
                days = setOf(today, today.minusDays(1))
            } else {
                nextToken = changed.token
                // One old record must not make this read every day since. Its month is read by itself.
                val (old, recent) = changed.days.partition { it <= today.minusDays(Past.RECENT) }
                if (old.isNotEmpty()) PastWorker.again(context, old.min(), old.max())
                days = recent.toSet() + today
            }
        }
        if (days.isEmpty()) {
            store.remember("Nothing new.", "")
            return
        }
        val records = JSONArray()
        val windows = JSONArray()
        val skipped = mutableListOf<String>()
        val failed = mutableListOf<String>()
        val attempted = mutableListOf<String>()
        val start = days.min().atStartOfDay(zone).toInstant()
        val end = days.max().plusDays(1).atStartOfDay(zone).toInstant()
        if (canRead(granted, StepsRecord::class)) {
            take("steps", skipped, failed, attempted, records, windows) { localRecords, localWindows ->
                readSteps(client, days, localRecords, localWindows)
            }
        }
        if (canRead(granted, SleepSessionRecord::class)) {
            take("sleep", skipped, failed, attempted, records, windows) { localRecords, localWindows ->
                readSleep(client, start, end, localRecords, localWindows)
            }
        }
        if (canRead(granted, RestingHeartRateRecord::class)) {
            take("resting_hr", skipped, failed, attempted, records, windows) { localRecords, localWindows ->
                readResting(client, start, end, localRecords, localWindows)
            }
        }
        if (canRead(granted, WeightRecord::class)) {
            take("weight", skipped, failed, attempted, records, windows) { localRecords, localWindows ->
                readWeight(client, start, end, localRecords, localWindows)
            }
        }
        val hrStart = maxOf(start, Instant.now().minus(Duration.ofDays(2)))
        if (hrStart.isBefore(end) && canRead(granted, HeartRateRecord::class)) {
            take("heart_rate", skipped, failed, attempted, records, windows) { localRecords, localWindows ->
                readHeart(client, hrStart, end, localRecords, localWindows)
            }
        }
        readExtras(client, granted, days, start, end, records, windows, skipped, failed, attempted)
        if (attempted.isNotEmpty() && failed.size == attempted.size) {
            postWarning(base, token, failed)
            store.remember("Health Connect reads failed. Skipped: ${failed.joinToString()}.", "")
            return
        }
        val counts = postAll(base, token, records, windows, failed)
        if (failed.isEmpty()) {
            store.changesToken = nextToken
            store.changesTypes = typeKey
        }
        val grantedTypes = types.size
        val totalTypes = recordTypes().size
        val skipText = if (skipped.isEmpty()) "" else " Skipped: ${skipped.joinToString()}."
        store.remember("Synced ${records.length()} records.$skipText", counts, "Permissions: $grantedTypes of $totalTypes")
    }

    /**
     * One step of loading the older data: finding where it begins, or one month of it. It only adds. The server is
     * never told to clear a period, because Health Connect may hold less of the past than the dashboard does.
     */
    suspend fun older(state: PhoneState) {
        val link = link()
        val past = state.past
        if (past.firsts == null) {
            val firsts = firstDays(link, past.top)
            state.movePast { it.copy(firsts = firsts, tries = 0, why = "") }
            return
        }
        val (from, to) = past.part() ?: run {
            state.movePast { it.copy(state = Past.DONE) }
            return
        }
        val days = generateSequence(from) { it.plusDays(1) }.takeWhile { it < to }.toSet()
        val start = from.atStartOfDay(zone).toInstant()
        val end = to.atStartOfDay(zone).toInstant()
        val records = JSONArray()
        val failed = mutableListOf<String>()
        val attempted = mutableListOf<String>()
        val dropped = mutableSetOf<String>()
        // One permission at a time, so it is known which kinds failed.
        link.types.filter { nameOf(it) in past.kinds(to) }.groupBy { HealthPermission.getReadPermission(it) }.forEach { (permission, types) ->
            val granted = setOf(permission)
            val before = failed.size
            // The periods to clear are left unused on purpose.
            val windows = JSONArray()
            suspend fun read(name: String, type: KClass<out Record>, block: suspend (JSONArray, JSONArray) -> Unit) {
                if (canRead(granted, type)) take(name, mutableListOf(), failed, attempted, records, windows, block)
            }
            read("steps", StepsRecord::class) { rows, unused -> readSteps(link.client, days, rows, unused) }
            read("sleep", SleepSessionRecord::class) { rows, unused -> readSleep(link.client, start, end, rows, unused) }
            read("resting_hr", RestingHeartRateRecord::class) { rows, unused -> readResting(link.client, start, end, rows, unused) }
            read("weight", WeightRecord::class) { rows, unused -> readWeight(link.client, start, end, rows, unused) }
            read("heart_rate", HeartRateRecord::class) { rows, _ -> readHeartDays(link.client, days, rows) }
            readExtras(link.client, granted, days, start, end, records, windows, mutableListOf(), failed, attempted)
            if (failed.size > before) dropped += types.map { nameOf(it) }
        }
        // Reads can be refused for a while. A kind is given up only when it keeps failing and others do not.
        if (failed.isNotEmpty() && (failed.size == attempted.size || !past.lastTry)) throw IllegalStateException(NO_ANSWER)
        val rows = (0 until records.length()).map { records.getJSONObject(it) }.filterNot { it.optString("type") == "steps" && it.optLong("count") == 0L }
        val turnedAway = postOlder(link.base, link.token, rows)
        state.movePast { now ->
            // Older records can have changed while this month was read. Then it goes on from those.
            if (now.next != past.next || now.firsts == null) now else now.loaded(from, rows.size - turnedAway, turnedAway, failed.toSet(), dropped)
        }
    }

    /** The day of the first record of each kind before a day. A kind with none is left out. */
    private suspend fun firstDays(link: Link, before: LocalDate): Map<String, LocalDate> {
        val filter = TimeRangeFilter.before(before.atStartOfDay(zone).toInstant())
        val out = mutableMapOf<String, LocalDate>()
        var answered = 0
        link.types.forEach { type ->
            try {
                val first = link.client.readRecords(ReadRecordsRequest(recordType = type, timeRangeFilter = filter, ascendingOrder = true, pageSize = 1)).records.firstOrNull()
                answered++
                first?.let { startOf(it) }?.let { out[nameOf(type)] = it.atZone(zone).toLocalDate() }
            } catch (_: SecurityException) {
                // Allowed a moment ago and not now, or not allowed with the app closed.
            } catch (_: UnsupportedOperationException) {
                answered++
            }
        }
        if (answered == 0) throw IllegalStateException(NO_ANSWER)
        return out
    }

    /** Years of single heart readings are millions of rows, so the past gets one row a day: average, lowest, and highest. */
    private suspend fun readHeartDays(client: HealthConnectClient, days: Set<LocalDate>, records: JSONArray) {
        client.aggregateGroupByPeriod(
            AggregateGroupByPeriodRequest(
                metrics = setOf(HeartRateRecord.BPM_AVG, HeartRateRecord.BPM_MIN, HeartRateRecord.BPM_MAX, HeartRateRecord.MEASUREMENTS_COUNT),
                timeRangeFilter = TimeRangeFilter.between(days.min().atStartOfDay(), days.max().plusDays(1).atStartOfDay()),
                timeRangeSlicer = Period.ofDays(1),
            )
        ).forEach { bucket ->
            val mean = bucket.result[HeartRateRecord.BPM_AVG] ?: return@forEach
            val day = bucket.startTime.toLocalDate()
            records.put(span("heart_rate", "heart-$day", day.atStartOfDay(zone).toInstant(), day.plusDays(1).atStartOfDay(zone).toInstant())
                .put("mean", mean)
                .put("min", bucket.result[HeartRateRecord.BPM_MIN] ?: mean)
                .put("max", bucket.result[HeartRateRecord.BPM_MAX] ?: mean)
                .put("samples", (bucket.result[HeartRateRecord.MEASUREMENTS_COUNT] ?: 1L).coerceIn(1L, 5000L)))
        }
    }

    /**
     * Sends records in parts that the dashboard takes. It refuses a whole part for one impossible record, such as a
     * night of 40 hours, so a refused part is halved until only that record is left out. Returns how many were.
     */
    private suspend fun postOlder(base: String, token: String, rows: List<JSONObject>): Int {
        if (rows.isEmpty()) return 0
        val half = rows.size / 2
        suspend fun halves() = postOlder(base, token, rows.take(half)) + postOlder(base, token, rows.drop(half))
        if (rows.size > 1 && (rows.size > 400 || rows.sumOf { it.toString().toByteArray(Charsets.UTF_8).size + 1 } > 900000)) return halves()
        return try {
            val answer = parseJsonObject(post("$base/api/v1/health/ingest", token, JSONObject().put("source", "health_connect").put("records", JSONArray(rows)).toString()))
            answer.optInt("rejected")
        } catch (error: Refused) {
            if (error.code != 422) throw error
            if (rows.size == 1) 1 else halves()
        }
    }

    private data class ChangePage(val days: Set<LocalDate>, val token: String)

    private suspend fun dirtyDays(client: HealthConnectClient, token: String): ChangePage? {
        val days = mutableSetOf<LocalDate>()
        var next = token
        var guard = 0
        while (guard++ < 30) {
            val response = client.getChanges(next)
            if (response.changesTokenExpired) return null
            response.changes.forEach { change ->
                when (change) {
                    is UpsertionChange -> instantOf(change.record)?.atZone(zone)?.toLocalDate()?.let { days.add(it) }
                    is DeletionChange -> {
                        days.add(LocalDate.now(zone))
                        days.add(LocalDate.now(zone).minusDays(1))
                    }
                }
            }
            next = response.nextChangesToken
            if (!response.hasMore) {
                return ChangePage(days, next)
            }
        }
        return ChangePage(days, next)
    }

    private suspend fun readSteps(
        client: HealthConnectClient,
        days: Set<LocalDate>,
        records: JSONArray,
        windows: JSONArray,
    ) {
        val startLocal = days.min().atStartOfDay()
        val endLocal = days.max().plusDays(1).atStartOfDay()
        val start = startLocal.atZone(zone).toInstant()
        val end = endLocal.atZone(zone).toInstant()
        val grouped = client.aggregateGroupByPeriod(
            AggregateGroupByPeriodRequest(
                metrics = setOf(StepsRecord.COUNT_TOTAL),
                timeRangeFilter = TimeRangeFilter.between(startLocal, endLocal),
                timeRangeSlicer = Period.ofDays(1),
            )
        )
        grouped.forEach { bucket ->
            val count = bucket.result[StepsRecord.COUNT_TOTAL] ?: 0L
            val day = bucket.startTime.toLocalDate()
            val from = day.atStartOfDay(zone).toInstant()
            val to = day.plusDays(1).atStartOfDay(zone).toInstant()
            records.put(JSONObject()
                .put("type", "steps")
                .put("id", "steps-$day")
                .put("start", iso(from))
                .put("end", iso(to))
                .put("zone_offset_minutes", offset(from))
                .put("count", count))
        }
        windows.put(window("steps_day", start, end))
        val hourStart = maxOf(start, Instant.now().minus(Duration.ofDays(7)))
        val hourEnd = end
        if (!hourStart.isBefore(hourEnd)) return
        val hours = client.aggregateGroupByDuration(
            AggregateGroupByDurationRequest(
                metrics = setOf(StepsRecord.COUNT_TOTAL),
                timeRangeFilter = TimeRangeFilter.between(hourStart, hourEnd),
                timeRangeSlicer = Duration.ofHours(1),
            )
        )
        hours.forEach { bucket ->
            val count = bucket.result[StepsRecord.COUNT_TOTAL] ?: return@forEach
            if (count == 0L) return@forEach
            records.put(JSONObject()
                .put("type", "steps")
                .put("start", iso(bucket.startTime))
                .put("end", iso(bucket.endTime))
                .put("zone_offset_minutes", offset(bucket.startTime))
                .put("count", count))
        }
        windows.put(window("steps_bucket", hourStart, hourEnd))
    }

    private suspend fun readSleep(client: HealthConnectClient, start: Instant, end: Instant, records: JSONArray, windows: JSONArray) {
        readAll(client, SleepSessionRecord::class, TimeRangeFilter.between(start, end)).forEach { session ->
            val stages = JSONArray()
            session.stages.forEach { stage ->
                stages.put(JSONObject()
                    .put("stage", stageName(stage.stage))
                    .put("start", iso(stage.startTime))
                    .put("end", iso(stage.endTime)))
            }
            records.put(JSONObject()
                .put("type", "sleep")
                .put("id", session.metadata.id)
                .put("start", iso(session.startTime))
                .put("end", iso(session.endTime))
                .put("zone_offset_minutes", offset(session.endTime))
                .put("origin_pkg", session.metadata.dataOrigin.packageName)
                .put("stages", stages))
        }
        windows.put(window("sleep", start, end))
    }

    private suspend fun readResting(client: HealthConnectClient, start: Instant, end: Instant, records: JSONArray, windows: JSONArray) {
        readAll(client, RestingHeartRateRecord::class, TimeRangeFilter.between(start, end)).forEach { row ->
            records.put(JSONObject()
                .put("type", "resting_heart_rate")
                .put("id", row.metadata.id)
                .put("start", iso(row.time))
                .put("zone_offset_minutes", offset(row.time))
                .put("origin_pkg", row.metadata.dataOrigin.packageName)
                .put("bpm", row.beatsPerMinute))
        }
        windows.put(window("resting_hr", start, end))
    }

    private suspend fun readWeight(client: HealthConnectClient, start: Instant, end: Instant, records: JSONArray, windows: JSONArray) {
        readAll(client, WeightRecord::class, TimeRangeFilter.between(start, end)).forEach { row ->
            records.put(JSONObject()
                .put("type", "weight")
                .put("id", row.metadata.id)
                .put("start", iso(row.time))
                .put("zone_offset_minutes", offset(row.time))
                .put("origin_pkg", row.metadata.dataOrigin.packageName)
                .put("kg", row.weight.inKilograms))
        }
        windows.put(window("weight", start, end))
    }

    private suspend fun readHeart(client: HealthConnectClient, start: Instant, end: Instant, records: JSONArray, windows: JSONArray) {
        val buckets = linkedMapOf<Long, MutableList<Long>>()
        readAll(client, HeartRateRecord::class, TimeRangeFilter.between(start, end)).forEach { row ->
            row.samples.forEach { sample ->
                val key = sample.time.epochSecond / 300 * 300
                buckets.getOrPut(key) { mutableListOf() }.add(sample.beatsPerMinute)
            }
        }
        buckets.forEach { (key, beats) ->
            val from = Instant.ofEpochSecond(key)
            records.put(JSONObject()
                .put("type", "heart_rate")
                .put("start", iso(from))
                .put("end", iso(from.plusSeconds(300)))
                .put("zone_offset_minutes", offset(from))
                .put("mean", beats.average())
                .put("min", beats.min())
                .put("max", beats.max())
                .put("samples", beats.size))
        }
        windows.put(window("heart_rate", start, end))
    }

    private suspend fun readExtras(
        client: HealthConnectClient,
        granted: Set<String>,
        days: Set<LocalDate>,
        start: Instant,
        end: Instant,
        records: JSONArray,
        windows: JSONArray,
        skipped: MutableList<String>,
        failed: MutableList<String>,
        attempted: MutableList<String>,
    ) {
        val filter = TimeRangeFilter.between(start, end)
        if (canRead(granted, BodyFatRecord::class)) take("body_fat", skipped, failed, attempted, records, windows) { localRecords, localWindows ->
            readAll(client, BodyFatRecord::class, filter).forEach { row ->
                localRecords.put(point("body_fat", row.metadata.id, row.time, row.metadata.dataOrigin.packageName).put("percent", row.percentage.value))
            }
            localWindows.put(window("body_fat", start, end))
        }
        if (canRead(granted, LeanBodyMassRecord::class)) take("lean_body_mass", skipped, failed, attempted, records, windows) { localRecords, localWindows ->
            readAll(client, LeanBodyMassRecord::class, filter).forEach { row ->
                localRecords.put(point("lean_body_mass", row.metadata.id, row.time, row.metadata.dataOrigin.packageName).put("kg", row.mass.inKilograms))
            }
            localWindows.put(window("lean_body_mass", start, end))
        }
        if (canRead(granted, BoneMassRecord::class)) take("bone_mass", skipped, failed, attempted, records, windows) { localRecords, localWindows ->
            readAll(client, BoneMassRecord::class, filter).forEach { row ->
                localRecords.put(point("bone_mass", row.metadata.id, row.time, row.metadata.dataOrigin.packageName).put("kg", row.mass.inKilograms))
            }
            localWindows.put(window("bone_mass", start, end))
        }
        if (canRead(granted, BodyWaterMassRecord::class)) take("body_water", skipped, failed, attempted, records, windows) { localRecords, localWindows ->
            readAll(client, BodyWaterMassRecord::class, filter).forEach { row ->
                localRecords.put(point("body_water", row.metadata.id, row.time, row.metadata.dataOrigin.packageName).put("kg", row.mass.inKilograms))
            }
            localWindows.put(window("body_water", start, end))
        }
        if (canRead(granted, BasalMetabolicRateRecord::class)) take("bmr", skipped, failed, attempted, records, windows) { localRecords, localWindows ->
            readAll(client, BasalMetabolicRateRecord::class, filter).forEach { row ->
                localRecords.put(point("bmr", row.metadata.id, row.time, row.metadata.dataOrigin.packageName).put("kcal", row.basalMetabolicRate.inKilocaloriesPerDay))
            }
            localWindows.put(window("bmr", start, end))
        }
        if (canRead(granted, HeightRecord::class)) take("height", skipped, failed, attempted, records, windows) { localRecords, localWindows ->
            readAll(client, HeightRecord::class, filter).forEach { row ->
                localRecords.put(point("height", row.metadata.id, row.time, row.metadata.dataOrigin.packageName).put("cm", row.height.inMeters * 100.0))
            }
            localWindows.put(window("height", start, end))
        }
        if (canRead(granted, HeartRateVariabilityRmssdRecord::class)) take("hrv", skipped, failed, attempted, records, windows) { localRecords, localWindows ->
            readAll(client, HeartRateVariabilityRmssdRecord::class, filter).forEach { row ->
                localRecords.put(point("hrv", row.metadata.id, row.time, row.metadata.dataOrigin.packageName).put("ms", row.heartRateVariabilityMillis))
            }
            localWindows.put(window("hrv", start, end))
        }
        if (canRead(granted, OxygenSaturationRecord::class)) take("oxygen_sat", skipped, failed, attempted, records, windows) { localRecords, localWindows ->
            readAll(client, OxygenSaturationRecord::class, filter).forEach { row ->
                localRecords.put(point("oxygen_saturation", row.metadata.id, row.time, row.metadata.dataOrigin.packageName).put("percent", row.percentage.value))
            }
            localWindows.put(window("oxygen_sat", start, end))
        }
        if (canRead(granted, RespiratoryRateRecord::class)) take("resp_rate", skipped, failed, attempted, records, windows) { localRecords, localWindows ->
            readAll(client, RespiratoryRateRecord::class, filter).forEach { row ->
                localRecords.put(point("respiratory_rate", row.metadata.id, row.time, row.metadata.dataOrigin.packageName).put("rate", row.rate))
            }
            localWindows.put(window("resp_rate", start, end))
        }
        if (canRead(granted, BloodPressureRecord::class)) take("blood_pressure", skipped, failed, attempted, records, windows) { localRecords, localWindows ->
            readAll(client, BloodPressureRecord::class, filter).forEach { row ->
                localRecords.put(point("blood_pressure", row.metadata.id, row.time, row.metadata.dataOrigin.packageName)
                    .put("systolic", row.systolic.inMillimetersOfMercury)
                    .put("diastolic", row.diastolic.inMillimetersOfMercury))
            }
            localWindows.put(window("blood_pressure", start, end))
        }
        if (canRead(granted, BodyTemperatureRecord::class)) take("body_temp", skipped, failed, attempted, records, windows) { localRecords, localWindows ->
            readAll(client, BodyTemperatureRecord::class, filter).forEach { row ->
                localRecords.put(point("body_temperature", row.metadata.id, row.time, row.metadata.dataOrigin.packageName).put("celsius", row.temperature.inCelsius))
            }
            localWindows.put(window("body_temp", start, end))
        }
        if (canRead(granted, BasalBodyTemperatureRecord::class)) take("basal_temp", skipped, failed, attempted, records, windows) { localRecords, localWindows ->
            readAll(client, BasalBodyTemperatureRecord::class, filter).forEach { row ->
                localRecords.put(point("basal_body_temperature", row.metadata.id, row.time, row.metadata.dataOrigin.packageName).put("celsius", row.temperature.inCelsius))
            }
            localWindows.put(window("basal_temp", start, end))
        }
        if (canRead(granted, Vo2MaxRecord::class)) take("vo2_max", skipped, failed, attempted, records, windows) { localRecords, localWindows ->
            readAll(client, Vo2MaxRecord::class, filter).forEach { row ->
                localRecords.put(point("vo2_max", row.metadata.id, row.time, row.metadata.dataOrigin.packageName).put("vo2", row.vo2MillilitersPerMinuteKilogram))
            }
            localWindows.put(window("vo2_max", start, end))
        }
        if (canRead(granted, BloodGlucoseRecord::class)) take("glucose", skipped, failed, attempted, records, windows) { localRecords, localWindows ->
            readAll(client, BloodGlucoseRecord::class, filter).forEach { row ->
                localRecords.put(point("blood_glucose", row.metadata.id, row.time, row.metadata.dataOrigin.packageName).put("mg_dl", row.level.inMilligramsPerDeciliter).put("context", glucoseContext(row.relationToMeal)))
            }
            localWindows.put(window("glucose", start, end))
        }
        if (featureOn(client, HealthConnectFeatures.FEATURE_SKIN_TEMPERATURE) && canRead(granted, SkinTemperatureRecord::class)) {
            take("skin_temp", skipped, failed, attempted, records, windows) { localRecords, localWindows ->
                readAll(client, SkinTemperatureRecord::class, filter).forEach { row ->
                    if (row.deltas.isEmpty()) return@forEach
                    val body = span("skin_temperature", row.metadata.id, row.startTime, row.endTime, row.metadata.dataOrigin.packageName)
                    body.put("delta_c", row.deltas.map { it.delta.inCelsius }.average())
                    row.baseline?.let { body.put("baseline_c", it.inCelsius) }
                    localRecords.put(body)
                }
                localWindows.put(window("skin_temp", start, end))
            }
        } else if (canRead(granted, SkinTemperatureRecord::class)) {
            skipped.add("skin_temp")
        }
        if (canRead(granted, ActiveCaloriesBurnedRecord::class)) take("active_kcal", skipped, failed, attempted, records, windows) { localRecords, localWindows ->
            readDaily(client, days, ActiveCaloriesBurnedRecord.ACTIVE_CALORIES_TOTAL, "active_calories", "active_kcal", "kcal", localRecords, localWindows) { value ->
                (value as? Energy)?.inKilocalories
            }
        }
        if (canRead(granted, TotalCaloriesBurnedRecord::class)) take("total_kcal", skipped, failed, attempted, records, windows) { localRecords, localWindows ->
            readDaily(client, days, TotalCaloriesBurnedRecord.ENERGY_TOTAL, "total_calories", "total_kcal", "kcal", localRecords, localWindows) { value ->
                (value as? Energy)?.inKilocalories
            }
        }
        if (canRead(granted, DistanceRecord::class)) take("distance", skipped, failed, attempted, records, windows) { localRecords, localWindows ->
            readDaily(client, days, DistanceRecord.DISTANCE_TOTAL, "distance", "distance", "meters", localRecords, localWindows) { value ->
                (value as? Length)?.inMeters
            }
        }
        if (canRead(granted, FloorsClimbedRecord::class)) take("floors", skipped, failed, attempted, records, windows) { localRecords, localWindows ->
            readDaily(client, days, FloorsClimbedRecord.FLOORS_CLIMBED_TOTAL, "floors_climbed", "floors", "floors", localRecords, localWindows) { value ->
                (value as? Number)?.toDouble()
            }
        }
        if (canRead(granted, ElevationGainedRecord::class)) take("elevation", skipped, failed, attempted, records, windows) { localRecords, localWindows ->
            readDaily(client, days, ElevationGainedRecord.ELEVATION_GAINED_TOTAL, "elevation", "elevation", "meters", localRecords, localWindows) { value ->
                (value as? Length)?.inMeters
            }
        }
        if (canRead(granted, HydrationRecord::class)) take("hydration", skipped, failed, attempted, records, windows) { localRecords, localWindows ->
            readAll(client, HydrationRecord::class, filter).forEach { row ->
                localRecords.put(span("hydration", row.metadata.id, row.startTime, row.endTime, row.metadata.dataOrigin.packageName).put("ml", row.volume.inMilliliters))
            }
            localWindows.put(window("hydration", start, end))
        }
        if (canRead(granted, WheelchairPushesRecord::class)) take("wheelchair", skipped, failed, attempted, records, windows) { localRecords, localWindows ->
            readDaily(client, days, WheelchairPushesRecord.COUNT_TOTAL, "wheelchair_pushes", "wheelchair", "count", localRecords, localWindows) { value ->
                (value as? Number)?.toDouble()
            }
        }
        if (canRead(granted, SpeedRecord::class)) take("speed", skipped, failed, attempted, records, windows) { localRecords, localWindows ->
            readAll(client, SpeedRecord::class, filter).forEach { row ->
                val values = row.samples.map { it.speed.inMetersPerSecond }
                if (values.isEmpty()) return@forEach
                localRecords.put(span("speed", row.metadata.id, row.startTime, row.endTime, row.metadata.dataOrigin.packageName)
                    .put("mean", values.average()).put("min", values.min()).put("max", values.max()).put("samples", values.size))
            }
            localWindows.put(window("speed", start, end))
        }
        if (canRead(granted, PowerRecord::class)) take("power", skipped, failed, attempted, records, windows) { localRecords, localWindows ->
            readAll(client, PowerRecord::class, filter).forEach { row ->
                val values = row.samples.map { it.power.inWatts }
                if (values.isEmpty()) return@forEach
                localRecords.put(span("power", row.metadata.id, row.startTime, row.endTime, row.metadata.dataOrigin.packageName)
                    .put("mean", values.average()).put("min", values.min()).put("max", values.max()).put("samples", values.size))
            }
            localWindows.put(window("power", start, end))
        }
        if (canRead(granted, CyclingPedalingCadenceRecord::class)) take("cycle_rpm", skipped, failed, attempted, records, windows) { localRecords, localWindows ->
            readAll(client, CyclingPedalingCadenceRecord::class, filter).forEach { row ->
                val values = row.samples.map { it.revolutionsPerMinute }
                if (values.isEmpty()) return@forEach
                localRecords.put(span("cycling_cadence", row.metadata.id, row.startTime, row.endTime, row.metadata.dataOrigin.packageName)
                    .put("mean", values.average()).put("min", values.min()).put("max", values.max()).put("samples", values.size))
            }
            localWindows.put(window("cycle_rpm", start, end))
        }
        if (canRead(granted, StepsCadenceRecord::class)) take("steps_cadence", skipped, failed, attempted, records, windows) { localRecords, localWindows ->
            readAll(client, StepsCadenceRecord::class, filter).forEach { row ->
                val values = row.samples.map { it.rate }
                if (values.isEmpty()) return@forEach
                localRecords.put(span("steps_cadence", row.metadata.id, row.startTime, row.endTime, row.metadata.dataOrigin.packageName)
                    .put("mean", values.average()).put("min", values.min()).put("max", values.max()).put("samples", values.size))
            }
            localWindows.put(window("steps_cadence", start, end))
        }
        if (canRead(granted, NutritionRecord::class)) take("nutrition", skipped, failed, attempted, records, windows) { localRecords, localWindows ->
            readAll(client, NutritionRecord::class, filter).forEach { row ->
                val body = span("nutrition", row.metadata.id, row.startTime, row.endTime, row.metadata.dataOrigin.packageName)
                    .put("name", row.name ?: "")
                    .put("meal_type", mealName(row.mealType))
                row.energy?.let { body.put("kcal", it.inKilocalories) }
                row.energyFromFat?.let { body.put("energy_from_fat_kcal", it.inKilocalories) }
                putMass(body, "protein_g", row.protein)
                putMass(body, "carb_g", row.totalCarbohydrate)
                putMass(body, "fat_g", row.totalFat)
                putMass(body, "fiber_g", row.dietaryFiber)
                putMass(body, "sugar_g", row.sugar)
                putMass(body, "sodium_g", row.sodium)
                putMass(body, "saturated_fat_g", row.saturatedFat)
                putMass(body, "unsaturated_fat_g", row.unsaturatedFat)
                putMass(body, "monounsaturated_fat_g", row.monounsaturatedFat)
                putMass(body, "polyunsaturated_fat_g", row.polyunsaturatedFat)
                putMass(body, "trans_fat_g", row.transFat)
                putMass(body, "cholesterol_g", row.cholesterol)
                putMass(body, "caffeine_g", row.caffeine)
                putMass(body, "biotin_g", row.biotin)
                putMass(body, "calcium_g", row.calcium)
                putMass(body, "chloride_g", row.chloride)
                putMass(body, "chromium_g", row.chromium)
                putMass(body, "copper_g", row.copper)
                putMass(body, "folate_g", row.folate)
                putMass(body, "folic_acid_g", row.folicAcid)
                putMass(body, "iodine_g", row.iodine)
                putMass(body, "iron_g", row.iron)
                putMass(body, "magnesium_g", row.magnesium)
                putMass(body, "manganese_g", row.manganese)
                putMass(body, "molybdenum_g", row.molybdenum)
                putMass(body, "niacin_g", row.niacin)
                putMass(body, "pantothenic_acid_g", row.pantothenicAcid)
                putMass(body, "phosphorus_g", row.phosphorus)
                putMass(body, "potassium_g", row.potassium)
                putMass(body, "riboflavin_g", row.riboflavin)
                putMass(body, "selenium_g", row.selenium)
                putMass(body, "thiamin_g", row.thiamin)
                putMass(body, "vitamin_a_g", row.vitaminA)
                putMass(body, "vitamin_b12_g", row.vitaminB12)
                putMass(body, "vitamin_b6_g", row.vitaminB6)
                putMass(body, "vitamin_c_g", row.vitaminC)
                putMass(body, "vitamin_d_g", row.vitaminD)
                putMass(body, "vitamin_e_g", row.vitaminE)
                putMass(body, "vitamin_k_g", row.vitaminK)
                putMass(body, "zinc_g", row.zinc)
                localRecords.put(body)
            }
            localWindows.put(window("nutrition", start, end))
        }
        if (canRead(granted, ExerciseSessionRecord::class)) take("exercise", skipped, failed, attempted, records, windows) { localRecords, localWindows ->
            readAll(client, ExerciseSessionRecord::class, filter).forEach { row ->
                localRecords.put(span("exercise", row.metadata.id, row.startTime, row.endTime, row.metadata.dataOrigin.packageName)
                    .put("exercise_type", exerciseName(row.exerciseType))
                    .put("title", row.title ?: "")
                    .put("notes", row.notes ?: "")
                    .put("origin_pkg", row.metadata.dataOrigin.packageName))
            }
            localWindows.put(window("exercise", start, end))
        }
        if (featureOn(client, HealthConnectFeatures.FEATURE_PLANNED_EXERCISE) && canRead(granted, PlannedExerciseSessionRecord::class)) {
            take("planned_exercise", skipped, failed, attempted, records, windows) { localRecords, localWindows ->
                readAll(client, PlannedExerciseSessionRecord::class, filter).forEach { row ->
                    localRecords.put(span("planned_exercise", row.metadata.id, row.startTime, row.endTime, row.metadata.dataOrigin.packageName)
                        .put("exercise_type", exerciseName(row.exerciseType))
                        .put("title", row.title ?: "")
                        .put("origin_pkg", row.metadata.dataOrigin.packageName))
                }
                localWindows.put(window("planned_exercise", start, end))
            }
        } else if (canRead(granted, PlannedExerciseSessionRecord::class)) {
            skipped.add("planned_exercise")
        }
        if (featureOn(client, HealthConnectFeatures.FEATURE_MINDFULNESS_SESSION) && canRead(granted, MindfulnessSessionRecord::class)) {
            take("mindfulness", skipped, failed, attempted, records, windows) { localRecords, localWindows ->
                readAll(client, MindfulnessSessionRecord::class, filter).forEach { row ->
                    localRecords.put(span("mindfulness", row.metadata.id, row.startTime, row.endTime, row.metadata.dataOrigin.packageName)
                        .put("session_type", mindfulnessName(row.mindfulnessSessionType))
                        .put("title", row.title ?: "")
                        .put("notes", row.notes ?: ""))
                }
                localWindows.put(window("mindfulness", start, end))
            }
        } else if (canRead(granted, MindfulnessSessionRecord::class)) {
            skipped.add("mindfulness")
        }
    }

    private suspend fun readDaily(
        client: HealthConnectClient,
        days: Set<LocalDate>,
        metric: androidx.health.connect.client.aggregate.AggregateMetric<*>,
        type: String,
        kind: String,
        field: String,
        records: JSONArray,
        windows: JSONArray,
        valueOf: (Any?) -> Double?,
    ) {
        val startLocal = days.min().atStartOfDay()
        val endLocal = days.max().plusDays(1).atStartOfDay()
        val start = startLocal.atZone(zone).toInstant()
        val end = endLocal.atZone(zone).toInstant()
        val grouped = client.aggregateGroupByPeriod(
            AggregateGroupByPeriodRequest(
                metrics = setOf(metric),
                timeRangeFilter = TimeRangeFilter.between(startLocal, endLocal),
                timeRangeSlicer = Period.ofDays(1),
            )
        )
        grouped.forEach { bucket ->
            val value = valueOf(bucket.result[metric]) ?: return@forEach
            val day = bucket.startTime.toLocalDate()
            val from = day.atStartOfDay(zone).toInstant()
            val to = day.plusDays(1).atStartOfDay(zone).toInstant()
            records.put(span(type, "$kind-$day", from, to).put(field, value))
        }
        windows.put(window(kind, start, end))
    }

    private suspend fun <T : Record> readAll(
        client: HealthConnectClient,
        type: KClass<T>,
        filter: TimeRangeFilter,
    ): List<T> {
        val out = mutableListOf<T>()
        var page: String? = null
        do {
            val response = client.readRecords(
                ReadRecordsRequest(recordType = type, timeRangeFilter = filter, pageToken = page)
            )
            out += response.records
            page = response.pageToken
        } while (page != null)
        return out
    }

    private suspend fun postAll(base: String, token: String, records: JSONArray, windows: JSONArray, failed: List<String>): String {
        val pending = mutableListOf<JSONObject>()
        for (index in 0 until windows.length()) pending.add(windows.getJSONObject(index))
        if (records.length() == 0) {
            if (pending.isEmpty()) return "0 records"
            val body = JSONObject().put("source", "health_connect").put("records", JSONArray()).put("replace", JSONArray(pending))
            attachFailed(body, failed)
            post(base.trimEnd('/') + "/api/v1/health/ingest", token, body.toString())
            return "0 records"
        }
        val totals = JSONObject()
        var sent = 0
        while (sent < records.length()) {
            val slice = JSONArray()
            var end = sent
            var bytes = 64
            while (end < records.length() && end - sent < 400) {
                val row = records.getJSONObject(end)
                val size = row.toString().toByteArray(Charsets.UTF_8).size + 1
                if (end > sent && bytes + size > 900000) break
                slice.put(row)
                bytes += size
                end++
            }
            val kinds = mutableSetOf<String>()
            for (index in 0 until slice.length()) {
                val type = slice.getJSONObject(index).optString("type")
                if (type == "steps") {
                    kinds.add("steps_day")
                    kinds.add("steps_bucket")
                } else {
                    kinds.add(kindOf(type))
                }
            }
            val replace = JSONArray()
            val keep = mutableListOf<JSONObject>()
            pending.forEach { window ->
                if (kinds.contains(window.optString("kind"))) replace.put(window) else keep.add(window)
            }
            pending.clear()
            pending.addAll(keep)
            val body = JSONObject().put("source", "health_connect").put("records", slice)
            if (replace.length() > 0) body.put("replace", replace)
            attachFailed(body, failed)
            val text = post(base.trimEnd('/') + "/api/v1/health/ingest", token, body.toString())
            val parsed = parseJsonObject(text)
            val counts = parsed.optJSONObject("counts")
            if (counts != null) {
                counts.keys().forEach { key ->
                    totals.put(key, totals.optInt(key) + counts.optInt(key))
                }
            }
            sent = end
        }
        if (pending.isNotEmpty()) {
            val body = JSONObject().put("source", "health_connect").put("records", JSONArray()).put("replace", JSONArray(pending))
            attachFailed(body, failed)
            post(base.trimEnd('/') + "/api/v1/health/ingest", token, body.toString())
        }
        return totals.toString()
    }

    private suspend fun postWarning(base: String, token: String, failed: List<String>) {
        val body = JSONObject().put("source", "health_connect").put("records", JSONArray())
        attachFailed(body, failed)
        post(base.trimEnd('/') + "/api/v1/health/ingest", token, body.toString())
    }

    private fun attachFailed(body: JSONObject, failed: List<String>) {
        if (failed.isEmpty()) return
        val names = JSONArray()
        failed.forEach { names.put(it) }
        body.put("skipped_types", names)
        body.put("bridge_warning", "Health Connect skipped some types.")
    }

    private suspend fun post(url: String, token: String, body: String): String = withContext(Dispatchers.IO) {
        val connection = (URL(url).openConnection() as HttpURLConnection)
        try {
            connection.requestMethod = "POST"
            connection.connectTimeout = 20000
            connection.readTimeout = 30000
            connection.doOutput = true
            connection.instanceFollowRedirects = false
            connection.setRequestProperty("Authorization", "Bearer $token")
            connection.setRequestProperty("Content-Type", "application/json; charset=utf-8")
            connection.setRequestProperty("Accept", "application/json")
            val accessId = store.accessClientId
            val accessSecret = store.accessClientSecret
            if (accessId.isNotBlank() && accessSecret.isNotBlank()) {
                connection.setRequestProperty("CF-Access-Client-Id", accessId)
                connection.setRequestProperty("CF-Access-Client-Secret", accessSecret)
            }
            connection.outputStream.use { it.write(body.toByteArray(Charsets.UTF_8)) }
            val code = connection.responseCode
            val stream = if (code in 200..299) connection.inputStream else connection.errorStream
            val text = stream?.bufferedReader()?.use { it.readText() }.orEmpty()
            if (code in 300..399) {
                throw IllegalStateException(redirectMessage(code, url, connection.getHeaderField("Location")))
            }
            if (code !in 200..299) {
                throw Refused(code)
            }
            parseJsonObject(text)
            text
        } finally {
            connection.disconnect()
        }
    }

    private fun parseJsonObject(text: String): JSONObject {
        val trimmed = text.trim()
        if (trimmed.isEmpty() || trimmed[0] != '{') {
            throw IllegalStateException("Dashboard returned a non-JSON response")
        }
        return try {
            JSONObject(trimmed)
        } catch (_: JSONException) {
            throw IllegalStateException("Dashboard returned a non-JSON response")
        }
    }

    private fun redirectMessage(code: Int, requestUrl: String, location: String?): String {
        val host = redirectHost(requestUrl, location)
        if (host.contains("cloudflareaccess.com", ignoreCase = true)) {
            return "Dashboard returned $code redirecting to $host. Cloudflare Access intercepted the request. Add a Bypass policy for /api/v1/health/ingest, or configure Cloudflare Access service token headers."
        }
        return "Dashboard returned $code redirecting to $host"
    }

    private fun redirectHost(requestUrl: String, location: String?): String {
        if (location.isNullOrBlank()) return "unknown"
        val resolvedHost = try {
            URL(URL(requestUrl), location).host
        } catch (_: MalformedURLException) {
            null
        }
        if (!resolvedHost.isNullOrBlank()) return resolvedHost
        val rawHost = try {
            URI(location).host
        } catch (_: URISyntaxException) {
            null
        }
        return rawHost?.takeIf { it.isNotBlank() } ?: location
    }

    private fun window(kind: String, start: Instant, end: Instant): JSONObject {
        return JSONObject().put("kind", kind).put("start", iso(start)).put("end", iso(end))
    }

    private fun iso(instant: Instant): String = DateTimeFormatter.ISO_INSTANT.format(instant)

    private fun offset(instant: Instant): Int = zone.rules.getOffset(instant).totalSeconds / 60

    private fun point(type: String, id: String, time: Instant, origin: String? = null): JSONObject {
        val body = JSONObject()
            .put("type", type)
            .put("id", id)
            .put("start", iso(time))
            .put("zone_offset_minutes", offset(time))
        if (!origin.isNullOrBlank()) body.put("origin_pkg", origin)
        return body
    }

    private fun putMass(body: JSONObject, key: String, mass: Mass?) {
        mass?.let { body.put(key, it.inGrams) }
    }

    private fun span(type: String, id: String, start: Instant, end: Instant, origin: String? = null): JSONObject {
        val body = JSONObject()
            .put("type", type)
            .put("id", id)
            .put("start", iso(start))
            .put("end", iso(end))
            .put("zone_offset_minutes", offset(start))
        if (!origin.isNullOrBlank()) body.put("origin_pkg", origin)
        return body
    }

    private fun glucoseContext(relation: Int): String = when (relation) {
        BloodGlucoseRecord.RELATION_TO_MEAL_FASTING -> "fasting"
        BloodGlucoseRecord.RELATION_TO_MEAL_BEFORE_MEAL -> "pre_meal"
        BloodGlucoseRecord.RELATION_TO_MEAL_AFTER_MEAL -> "post_meal"
        else -> "random"
    }

    private fun instantOf(record: Record): Instant? = when (record) {
        is StepsRecord -> record.startTime
        is SleepSessionRecord -> record.endTime
        is HeartRateRecord -> record.startTime
        is RestingHeartRateRecord -> record.time
        is WeightRecord -> record.time
        is BodyFatRecord -> record.time
        is LeanBodyMassRecord -> record.time
        is BoneMassRecord -> record.time
        is BodyWaterMassRecord -> record.time
        is BasalMetabolicRateRecord -> record.time
        is HeightRecord -> record.time
        is HeartRateVariabilityRmssdRecord -> record.time
        is OxygenSaturationRecord -> record.time
        is RespiratoryRateRecord -> record.time
        is BloodPressureRecord -> record.time
        is BodyTemperatureRecord -> record.time
        is BasalBodyTemperatureRecord -> record.time
        is Vo2MaxRecord -> record.time
        is BloodGlucoseRecord -> record.time
        is SkinTemperatureRecord -> record.startTime
        is ActiveCaloriesBurnedRecord -> record.startTime
        is TotalCaloriesBurnedRecord -> record.startTime
        is DistanceRecord -> record.startTime
        is FloorsClimbedRecord -> record.startTime
        is ElevationGainedRecord -> record.startTime
        is HydrationRecord -> record.startTime
        is WheelchairPushesRecord -> record.startTime
        is SpeedRecord -> record.startTime
        is PowerRecord -> record.startTime
        is CyclingPedalingCadenceRecord -> record.startTime
        is StepsCadenceRecord -> record.startTime
        is NutritionRecord -> record.startTime
        is ExerciseSessionRecord -> record.startTime
        is PlannedExerciseSessionRecord -> record.startTime
        is MindfulnessSessionRecord -> record.startTime
        else -> null
    }

    /** instantOf gives the day a night belongs to, which is its end. Reads go by the start. */
    private fun startOf(record: Record): Instant? = if (record is SleepSessionRecord) record.startTime else instantOf(record)

    private fun nameOf(type: KClass<out Record>): String = type.simpleName ?: type.toString()

    private fun stageName(stage: Int): String = when (stage) {
        SleepSessionRecord.STAGE_TYPE_DEEP -> "deep"
        SleepSessionRecord.STAGE_TYPE_LIGHT -> "light"
        SleepSessionRecord.STAGE_TYPE_REM -> "rem"
        SleepSessionRecord.STAGE_TYPE_AWAKE -> "awake"
        else -> "unknown"
    }

    private fun mealName(type: Int): String = when (type) {
        1 -> "breakfast"
        2 -> "lunch"
        3 -> "dinner"
        4 -> "snack"
        else -> "unknown"
    }

    private fun mindfulnessName(type: Int): String = when (type) {
        MindfulnessSessionRecord.MINDFULNESS_SESSION_TYPE_MEDITATION -> "meditation"
        MindfulnessSessionRecord.MINDFULNESS_SESSION_TYPE_BREATHING -> "breathing"
        MindfulnessSessionRecord.MINDFULNESS_SESSION_TYPE_MUSIC -> "music"
        MindfulnessSessionRecord.MINDFULNESS_SESSION_TYPE_MOVEMENT -> "movement"
        MindfulnessSessionRecord.MINDFULNESS_SESSION_TYPE_UNGUIDED -> "unguided"
        else -> "unknown"
    }

    private fun exerciseName(type: Int): String = when (type) {
        ExerciseSessionRecord.EXERCISE_TYPE_BIKING -> "biking"
        ExerciseSessionRecord.EXERCISE_TYPE_BIKING_STATIONARY -> "biking_stationary"
        ExerciseSessionRecord.EXERCISE_TYPE_HIKING -> "hiking"
        ExerciseSessionRecord.EXERCISE_TYPE_RUNNING -> "running"
        ExerciseSessionRecord.EXERCISE_TYPE_RUNNING_TREADMILL -> "running_treadmill"
        ExerciseSessionRecord.EXERCISE_TYPE_WALKING -> "walking"
        ExerciseSessionRecord.EXERCISE_TYPE_SWIMMING_POOL -> "swimming_pool"
        ExerciseSessionRecord.EXERCISE_TYPE_SWIMMING_OPEN_WATER -> "swimming_open_water"
        ExerciseSessionRecord.EXERCISE_TYPE_STRENGTH_TRAINING -> "strength_training"
        ExerciseSessionRecord.EXERCISE_TYPE_WEIGHTLIFTING -> "weightlifting"
        ExerciseSessionRecord.EXERCISE_TYPE_YOGA -> "yoga"
        ExerciseSessionRecord.EXERCISE_TYPE_HIGH_INTENSITY_INTERVAL_TRAINING -> "hiit"
        ExerciseSessionRecord.EXERCISE_TYPE_ELLIPTICAL -> "elliptical"
        ExerciseSessionRecord.EXERCISE_TYPE_ROWING -> "rowing"
        ExerciseSessionRecord.EXERCISE_TYPE_ROWING_MACHINE -> "rowing_machine"
        else -> "other_workout"
    }

    private fun kindOf(type: String): String = when (type) {
        "steps" -> "steps_day"
        "sleep" -> "sleep"
        "heart_rate" -> "heart_rate"
        "resting_heart_rate" -> "resting_hr"
        "weight" -> "weight"
        "body_fat" -> "body_fat"
        "lean_body_mass" -> "lean_body_mass"
        "bone_mass" -> "bone_mass"
        "body_water" -> "body_water"
        "bmr" -> "bmr"
        "height" -> "height"
        "hrv" -> "hrv"
        "oxygen_saturation" -> "oxygen_sat"
        "respiratory_rate" -> "resp_rate"
        "blood_pressure" -> "blood_pressure"
        "body_temperature" -> "body_temp"
        "skin_temperature" -> "skin_temp"
        "basal_body_temperature" -> "basal_temp"
        "vo2_max" -> "vo2_max"
        "exercise" -> "exercise"
        "planned_exercise" -> "planned_exercise"
        "active_calories" -> "active_kcal"
        "total_calories" -> "total_kcal"
        "distance" -> "distance"
        "floors_climbed" -> "floors"
        "hydration" -> "hydration"
        "blood_glucose" -> "glucose"
        "nutrition" -> "nutrition"
        "elevation" -> "elevation"
        "speed" -> "speed"
        "power" -> "power"
        "cycling_cadence" -> "cycle_rpm"
        "steps_cadence" -> "steps_cadence"
        "wheelchair_pushes" -> "wheelchair"
        "mindfulness" -> "mindfulness"
        else -> type
    }

    private fun canRead(granted: Set<String>, type: KClass<out Record>): Boolean {
        return granted.contains(HealthPermission.getReadPermission(type))
    }

    private fun featureOn(client: HealthConnectClient, feature: Int): Boolean {
        return try {
            client.features.getFeatureStatus(feature) == HealthConnectFeatures.FEATURE_STATUS_AVAILABLE
        } catch (_: Exception) {
            // Older Health Connect builds throw when a feature flag is unknown.
            false
        }
    }

    private suspend fun take(
        name: String,
        skipped: MutableList<String>,
        failed: MutableList<String>,
        attempted: MutableList<String>,
        records: JSONArray,
        windows: JSONArray,
        block: suspend (JSONArray, JSONArray) -> Unit,
    ) {
        attempted.add(name)
        val localRecords = JSONArray()
        val localWindows = JSONArray()
        try {
            block(localRecords, localWindows)
            append(records, localRecords)
            append(windows, localWindows)
        } catch (error: CancellationException) {
            throw error
        } catch (_: SecurityException) {
            skipped.add(name)
            failed.add(name)
        } catch (_: UnsupportedOperationException) {
            skipped.add(name)
            failed.add(name)
        } catch (_: IllegalStateException) {
            skipped.add(name)
            failed.add(name)
        } catch (_: IllegalArgumentException) {
            skipped.add(name)
            failed.add(name)
        } catch (_: IOException) {
            skipped.add(name)
            failed.add(name)
        } catch (_: RemoteException) {
            skipped.add(name)
            failed.add(name)
        }
    }

    private fun append(into: JSONArray, from: JSONArray) {
        for (index in 0 until from.length()) into.put(from.get(index))
    }

    private suspend fun changesToken(client: HealthConnectClient, types: Set<KClass<out Record>>): String {
        return try {
            client.getChangesToken(ChangesTokenRequest(types.ifEmpty { recordTypes() }))
        } catch (_: Exception) {
            // A mixed type set can fail on older providers; fall back to the original five.
            client.getChangesToken(ChangesTokenRequest(coreTypes()))
        }
    }

    private fun readableTypes(client: HealthConnectClient, granted: Set<String>): Set<KClass<out Record>> {
        return recordTypes().filter { type ->
            if (!granted.contains(HealthPermission.getReadPermission(type))) return@filter false
            when (type) {
                SkinTemperatureRecord::class -> featureOn(client, HealthConnectFeatures.FEATURE_SKIN_TEMPERATURE)
                MindfulnessSessionRecord::class -> featureOn(client, HealthConnectFeatures.FEATURE_MINDFULNESS_SESSION)
                PlannedExerciseSessionRecord::class -> featureOn(client, HealthConnectFeatures.FEATURE_PLANNED_EXERCISE)
                else -> true
            }
        }.toSet()
    }

    companion object {
        private const val NO_ANSWER = "Health Connect did not answer."

        /** Tests put a pretend Health Connect here. */
        internal var open: (Context) -> HealthConnectClient? = {
            if (HealthConnectClient.getSdkStatus(it) == HealthConnectClient.SDK_AVAILABLE) HealthConnectClient.getOrCreate(it) else null
        }

        internal var address: (String) -> String? = SettingsStore::normalizedHttps

        /** What loading older data needs besides the reads: more than 30 days back, and with the app closed. */
        suspend fun missingForPast(context: Context): Set<String> {
            val client = open(context) ?: return emptySet()
            val wanted = mapOf(
                HealthConnectFeatures.FEATURE_READ_HEALTH_DATA_HISTORY to HealthPermission.PERMISSION_READ_HEALTH_DATA_HISTORY,
                HealthConnectFeatures.FEATURE_READ_HEALTH_DATA_IN_BACKGROUND to HealthPermission.PERMISSION_READ_HEALTH_DATA_IN_BACKGROUND,
            ).filterKeys {
                try {
                    client.features.getFeatureStatus(it) == HealthConnectFeatures.FEATURE_STATUS_AVAILABLE
                } catch (_: Exception) {
                    // Older Health Connect builds throw when a feature flag is unknown.
                    false
                }
            }.values.toSet()
            return wanted - grantedOrNone(client)
        }

        /** The main screen asks this, and a Health Connect that does not answer must not close it. */
        private suspend fun grantedOrNone(client: HealthConnectClient): Set<String> = try {
            client.permissionController.getGrantedPermissions()
        } catch (error: CancellationException) {
            throw error
        } catch (_: Exception) {
            emptySet()
        }

        suspend fun readsClosed(context: Context): Boolean =
            HealthPermission.PERMISSION_READ_HEALTH_DATA_IN_BACKGROUND in open(context)?.let { grantedOrNone(it) }.orEmpty()

        @OptIn(ExperimentalMindfulnessSessionApi::class)
        fun permissions(context: Context): Set<String> {
            val wanted = mutableSetOf<String>()
            val client = open(context)
            fun on(feature: Int): Boolean {
                if (client == null) return false
                return try {
                    client.features.getFeatureStatus(feature) == HealthConnectFeatures.FEATURE_STATUS_AVAILABLE
                } catch (_: Exception) {
                    // Older Health Connect builds throw when a feature flag is unknown.
                    false
                }
            }
            recordTypes().forEach { type ->
                val allowed = when (type) {
                    SkinTemperatureRecord::class -> on(HealthConnectFeatures.FEATURE_SKIN_TEMPERATURE)
                    MindfulnessSessionRecord::class -> on(HealthConnectFeatures.FEATURE_MINDFULNESS_SESSION)
                    PlannedExerciseSessionRecord::class -> on(HealthConnectFeatures.FEATURE_PLANNED_EXERCISE)
                    else -> true
                }
                if (allowed) wanted.add(HealthPermission.getReadPermission(type))
            }
            if (on(HealthConnectFeatures.FEATURE_READ_HEALTH_DATA_IN_BACKGROUND)) {
                wanted.add(HealthPermission.PERMISSION_READ_HEALTH_DATA_IN_BACKGROUND)
            }
            return wanted
        }

        @OptIn(ExperimentalMindfulnessSessionApi::class)
        private fun recordTypes(): Set<KClass<out Record>> = setOf(
            StepsRecord::class,
            StepsCadenceRecord::class,
            SleepSessionRecord::class,
            HeartRateRecord::class,
            RestingHeartRateRecord::class,
            WeightRecord::class,
            BodyFatRecord::class,
            LeanBodyMassRecord::class,
            BoneMassRecord::class,
            BodyWaterMassRecord::class,
            BasalMetabolicRateRecord::class,
            HeightRecord::class,
            HeartRateVariabilityRmssdRecord::class,
            OxygenSaturationRecord::class,
            RespiratoryRateRecord::class,
            BloodPressureRecord::class,
            BodyTemperatureRecord::class,
            SkinTemperatureRecord::class,
            BasalBodyTemperatureRecord::class,
            Vo2MaxRecord::class,
            ExerciseSessionRecord::class,
            PlannedExerciseSessionRecord::class,
            ActiveCaloriesBurnedRecord::class,
            TotalCaloriesBurnedRecord::class,
            DistanceRecord::class,
            FloorsClimbedRecord::class,
            ElevationGainedRecord::class,
            HydrationRecord::class,
            BloodGlucoseRecord::class,
            NutritionRecord::class,
            SpeedRecord::class,
            PowerRecord::class,
            CyclingPedalingCadenceRecord::class,
            WheelchairPushesRecord::class,
            MindfulnessSessionRecord::class,
        )

        private fun coreTypes() = setOf(
            StepsRecord::class,
            SleepSessionRecord::class,
            HeartRateRecord::class,
            RestingHeartRateRecord::class,
            WeightRecord::class,
        )
    }
}
