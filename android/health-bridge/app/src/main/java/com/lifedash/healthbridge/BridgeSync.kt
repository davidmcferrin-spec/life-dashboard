package com.lifedash.healthbridge

import android.content.Context
import androidx.health.connect.client.HealthConnectClient
import androidx.health.connect.client.changes.DeletionChange
import androidx.health.connect.client.changes.UpsertionChange
import androidx.health.connect.client.permission.HealthPermission
import androidx.health.connect.client.records.HeartRateRecord
import androidx.health.connect.client.records.Record
import androidx.health.connect.client.records.RestingHeartRateRecord
import androidx.health.connect.client.records.SleepSessionRecord
import androidx.health.connect.client.records.StepsRecord
import androidx.health.connect.client.records.WeightRecord
import androidx.health.connect.client.request.AggregateGroupByDurationRequest
import androidx.health.connect.client.request.AggregateGroupByPeriodRequest
import androidx.health.connect.client.request.ChangesTokenRequest
import androidx.health.connect.client.request.ReadRecordsRequest
import androidx.health.connect.client.time.TimeRangeFilter
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.withContext
import org.json.JSONArray
import org.json.JSONException
import org.json.JSONObject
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

class BridgeSync(private val context: Context) {
    private val store = SettingsStore(context)
    private val zone = ZoneId.systemDefault()

    suspend fun run() {
        val base = SettingsStore.normalizedHttps(store.baseUrl)
        val token = store.token
        if (base == null) {
            store.remember("The dashboard URL must be https.", "")
            return
        }
        if (token.isBlank()) {
            store.remember("Set an ingest token first.", "")
            return
        }
        val status = HealthConnectClient.getSdkStatus(context)
        if (status != HealthConnectClient.SDK_AVAILABLE) {
            store.remember("Health Connect is not available on this phone.", "")
            return
        }
        val client = HealthConnectClient.getOrCreate(context)
        val granted = client.permissionController.getGrantedPermissions()
        if (!granted.containsAll(permissions())) {
            store.remember("Grant Health Connect read permission first.", "")
            return
        }
        val today = LocalDate.now(zone)
        val saved = store.changesToken
        val days: Set<LocalDate>
        val nextToken: String
        if (saved == null) {
            nextToken = client.getChangesToken(ChangesTokenRequest(recordTypes()))
            days = (0L..29L).map { today.minusDays(it) }.toSet()
        } else {
            val changed = dirtyDays(client, saved)
            if (changed == null) {
                nextToken = client.getChangesToken(ChangesTokenRequest(recordTypes()))
                days = setOf(today, today.minusDays(1))
            } else {
                nextToken = changed.token
                days = changed.days + today
            }
        }
        if (days.isEmpty()) {
            store.remember("Nothing new.", "")
            return
        }
        val records = JSONArray()
        val windows = JSONArray()
        val start = days.min().atStartOfDay(zone).toInstant()
        val end = days.max().plusDays(1).atStartOfDay(zone).toInstant()
        readSteps(client, days, records, windows)
        readSleep(client, start, end, records, windows)
        readResting(client, start, end, records, windows)
        readWeight(client, start, end, records, windows)
        val hrStart = maxOf(start, Instant.now().minus(Duration.ofDays(2)))
        if (hrStart.isBefore(end)) {
            readHeart(client, hrStart, end, records, windows)
        }
        val counts = postAll(base, token, records, windows)
        store.changesToken = nextToken
        store.remember("Synced.", counts)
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
            if (day !in days) return@forEach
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
        windows.put(window("sleep", start, end))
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
                .put("stages", stages))
        }
    }

    private suspend fun readResting(client: HealthConnectClient, start: Instant, end: Instant, records: JSONArray, windows: JSONArray) {
        windows.put(window("resting_hr", start, end))
        readAll(client, RestingHeartRateRecord::class, TimeRangeFilter.between(start, end)).forEach { row ->
            records.put(JSONObject()
                .put("type", "resting_heart_rate")
                .put("id", row.metadata.id)
                .put("start", iso(row.time))
                .put("zone_offset_minutes", offset(row.time))
                .put("bpm", row.beatsPerMinute))
        }
    }

    private suspend fun readWeight(client: HealthConnectClient, start: Instant, end: Instant, records: JSONArray, windows: JSONArray) {
        windows.put(window("weight", start, end))
        readAll(client, WeightRecord::class, TimeRangeFilter.between(start, end)).forEach { row ->
            records.put(JSONObject()
                .put("type", "weight")
                .put("id", row.metadata.id)
                .put("start", iso(row.time))
                .put("zone_offset_minutes", offset(row.time))
                .put("kg", row.weight.inKilograms))
        }
    }

    private suspend fun readHeart(client: HealthConnectClient, start: Instant, end: Instant, records: JSONArray, windows: JSONArray) {
        windows.put(window("heart_rate", start, end))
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
        } while (page != null && out.size < 4000)
        return out
    }

    private suspend fun postAll(base: String, token: String, records: JSONArray, windows: JSONArray): String {
        if (records.length() == 0) {
            if (windows.length() == 0) return "0 records"
            val body = JSONObject().put("source", "health_connect").put("records", JSONArray()).put("replace", windows)
            post(base.trimEnd('/') + "/api/v1/health/ingest", token, body.toString())
            return "0 records"
        }
        val totals = JSONObject()
        var sent = 0
        var first = true
        while (sent < records.length()) {
            val slice = JSONArray()
            val end = minOf(sent + 350, records.length())
            for (index in sent until end) slice.put(records.getJSONObject(index))
            val body = JSONObject().put("source", "health_connect").put("records", slice)
            if (first) body.put("replace", windows)
            first = false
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
        return totals.toString()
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
                throw IllegalStateException("Dashboard returned $code")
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

    private fun instantOf(record: Record): Instant? = when (record) {
        is StepsRecord -> record.startTime
        is SleepSessionRecord -> record.endTime
        is HeartRateRecord -> record.startTime
        is RestingHeartRateRecord -> record.time
        is WeightRecord -> record.time
        else -> null
    }

    private fun stageName(stage: Int): String = when (stage) {
        SleepSessionRecord.STAGE_TYPE_DEEP -> "deep"
        SleepSessionRecord.STAGE_TYPE_LIGHT -> "light"
        SleepSessionRecord.STAGE_TYPE_REM -> "rem"
        SleepSessionRecord.STAGE_TYPE_AWAKE -> "awake"
        else -> "unknown"
    }

    companion object {
        fun permissions(): Set<String> = setOf(
            HealthPermission.getReadPermission(StepsRecord::class),
            HealthPermission.getReadPermission(SleepSessionRecord::class),
            HealthPermission.getReadPermission(HeartRateRecord::class),
            HealthPermission.getReadPermission(RestingHeartRateRecord::class),
            HealthPermission.getReadPermission(WeightRecord::class),
        )

        private fun recordTypes() = setOf(
            StepsRecord::class,
            SleepSessionRecord::class,
            HeartRateRecord::class,
            RestingHeartRateRecord::class,
            WeightRecord::class,
        )
    }
}
