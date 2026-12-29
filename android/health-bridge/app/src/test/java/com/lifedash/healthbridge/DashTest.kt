package com.lifedash.healthbridge

import org.json.JSONArray
import org.json.JSONObject
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test

class DashTest {
    private fun row(state: String, extra: JSONObject.() -> Unit = {}) = JSONObject()
        .put("id", 7).put("external_id", JSONObject.NULL).put("name", "Tea").put("mode", "down").put("state", state)
        .put("duration_seconds", 300).put("started_at", JSONObject.NULL).put("ends_at", JSONObject.NULL)
        .put("finished_at", JSONObject.NULL).put("remaining_seconds", 300).put("elapsed_seconds", 0)
        .put("sound", "bell").put("ring_seconds", 60).put("snooze_minutes", 5).put("ring_phone", true).apply(extra)

    private fun one(row: JSONObject, serverNow: Long, phoneNow: Long) =
        DashTimer.fromAnswer(JSONObject().put("server_now", serverNow).put("timers", JSONArray().put(row)), phoneNow).single()

    @Test
    fun aWrongPhoneClockDoesNotMoveTheFinish() {
        val timer = one(row("running") { put("started_at", 1_000_000).put("ends_at", 1_300_000) }, 1_100_000, 5_100_000)
        assertEquals(200, timer.secondsAt(5_100_000))
        assertEquals(1, timer.secondsAt(5_299_999))
        assertEquals(DashTimer.DONE, timer.stateAt(5_300_000))
        assertEquals(0, timer.secondsAt(5_400_000))
    }

    @Test
    fun ringsForItsRingTimeOnly() {
        val timer = one(row("done") { put("finished_at", 10_000) }, 20_000, 20_000)
        assertTrue(timer.ringingAt(69_999))
        assertFalse(timer.ringingAt(70_000))
        assertFalse(one(row("idle"), 0, 0).ringingAt(0))
    }

    @Test
    fun pauseAndResumeKeepTheTimeLeft() {
        val running = one(row("idle"), 0, 0).after("start", 1_000)
        val paused = running.after("pause", 101_000)
        assertEquals(200, paused.secondsAt(900_000))
        assertEquals(1_100_000L, paused.after("start", 900_000).endsAt)
        assertEquals(300, paused.after("stop", 900_000).secondsAt(950_000))
    }

    @Test
    fun aStopwatchCountsUpThroughAPause() {
        val watch = one(row("idle") { put("mode", "up").put("duration_seconds", JSONObject.NULL) }, 0, 0).after("start", 0)
        assertNull(watch.endsAt)
        val again = watch.after("pause", 30_000).after("start", 100_000)
        assertEquals(40, again.secondsAt(110_000))
    }

    @Test
    fun snoozeRunsAgainForTheTimersOwnMinutes() {
        val rung = one(row("done") { put("finished_at", 1_000) }, 2_000, 2_000).after("snooze", 2_000)
        assertEquals(302_000L, rung.endsAt)
        assertEquals(DashTimer.RUNNING, rung.stateAt(2_000))
    }

    @Test
    fun aSlowAnswerDoesNotShiftATimer() {
        // Asked at 10,000 and answered at 12,000 on a phone whose clock matches the dashboard's.
        val answer = JSONObject().put("server_now", 11_000L).put("timers", JSONArray().put(row("running") { put("ends_at", 71_000L) }))
        assertEquals(71_000L, DashTimer.fromAnswer(answer, DashTimer.middle(10_000, 12_000)).single().endsAt)
    }

    @Test
    fun aTimerKeepsItsKeyOnceTheDashboardHasIt() {
        assertEquals("phone-abc", one(row("idle") { put("external_id", "phone-abc") }, 0, 0).key)
        assertEquals("timer-7", one(row("idle") { put("external_id", "pod-1") }, 0, 0).key)
    }

    @Test
    fun savedTimersReadBackTheSame() {
        val timer = one(row("paused") { put("remaining_seconds", 42) }, 0, 0)
        assertEquals(listOf(timer), DashTimer.fromSaved(JSONArray().put(timer.toJson())))
    }

    @Test
    fun ringingComesFirstThenTheNextToFinish() {
        val idle = one(row("idle"), 0, 0)
        val late = idle.copy(id = 1, state = "running", endsAt = 900_000)
        val soon = idle.copy(id = 2, state = "running", endsAt = 500_000)
        val done = idle.copy(id = 3, state = "done", finishedAt = 1)
        assertEquals(listOf(3L, 2L, 1L, 7L), DashTimer.order(listOf(idle, late, soon, done), 1_000).map { it.id })
    }

    @Test
    fun clockReadsAsAClock() {
        assertEquals("0:05", DashTimer.clock(5))
        assertEquals("25:00", DashTimer.clock(1500))
        assertEquals("1:01:01", DashTimer.clock(3661))
    }

    private fun item(kind: String, uid: String) = JSONObject().put("kind", kind).put("uid", uid).put("at", 0L)

    @Test
    fun waterWaitsPerDayUntilItIsConfirmed() {
        val box = Outbox(JSONArray()).plus(item("water", "a").put("ml", 250).put("date", "2026-01-02"))
            .plus(item("water", "b").put("ml", 500).put("date", "2026-01-01"))
        assertEquals(250, box.waterFor("2026-01-02"))
        assertEquals(0, box.without("a").waterFor("2026-01-02"))
        assertEquals("Old water is still sent", 2, box.fresh(Long.MAX_VALUE / 2).size)
    }

    @Test
    fun anOldStopIsDroppedAndANewOneLearnsItsTimer() {
        val box = Outbox(JSONArray()).plus(item("action", "a").put("key", "phone-x").put("id", -5L).put("action", "stop"))
        assertEquals(0, box.fresh(11 * 60_000L).size)
        assertEquals(9L, box.named("phone-x", 9).items().single().getLong("id"))
        assertEquals(-5L, box.named("phone-y", 9).items().single().getLong("id"))
    }

    @Test
    fun onlyALastingRefusalDropsATap() {
        assertTrue(Outbox.final(422) && Outbox.final(404))
        listOf(302, 401, 403, 429, 500, 503).forEach { assertFalse("$it", Outbox.final(it)) }
    }

    @Test
    fun aNewerTapWaitsForItsDashboardWithoutHoldingUpWater() {
        listOf(302, 403, 404).forEach { assertTrue("$it", Outbox.waits(Outbox.BOWEL, it)) }
        listOf(401, 422, 429, 503).forEach { assertFalse("$it", Outbox.waits(Outbox.BOWEL, it)) }
        assertFalse(Outbox.waits(Outbox.WATER, 403))
    }

    @Test
    fun drinksAddTheTapsTheDashboardHasNotSeen() {
        val answer = JSONObject().put("ag1", JSONObject.NULL).put("coffees", 1).put("ag1_ml", 300).put("coffee_ml", 200).put("coffees_that_count", 2)
        val day = "2026-01-02"
        val cup = item(Outbox.DRINK, "a").put("drink", Drinks.COFFEE).put("date", day)
        val one = Drinks.of(answer, true, emptyList(), day)
        assertEquals(listOf(1, 200, 300), listOf(one.coffees, one.ml(Drinks.COFFEE), one.ml(Drinks.AG1)))
        val two = Drinks.of(answer, true, listOf(cup, item(Outbox.DRINK, "b").put("drink", Drinks.AG1).put("date", day)), day)
        assertEquals(listOf(2, 0, 0), listOf(two.coffees, two.ml(Drinks.COFFEE), two.ml(Drinks.AG1)))
        assertTrue(two.ag1At != null)
        // Yesterday's answer still knows the sizes.
        val next = Drinks.of(answer, false, listOf(cup), "2026-01-03")
        assertEquals(listOf(0, 200), listOf(next.coffees, next.ml(Drinks.COFFEE)))
        val undone = Drinks.of(answer, true, listOf(item(Outbox.UNDO, "c").put("drink", Drinks.COFFEE).put("sent", true).put("date", day)), day)
        assertEquals(0, undone.coffees)
    }

    @Test
    fun theLastBowelMovementIsTheNewestByItsOwnTime() {
        val told = JSONObject().put("bristol_type", 4).put("logged_at", "2026-01-02T12:00:00+00:00")
        val noon = java.time.Instant.parse("2026-01-02T12:00:00Z").toEpochMilli()
        assertEquals(Bowel.Last(4, noon), Bowel.last(told, emptyList()))
        val older = item(Outbox.BOWEL, "a").put("type", 2).put("logged", noon - 1)
        assertEquals(4, Bowel.last(told, listOf(older))?.type)
        assertEquals(2, Bowel.last(null, listOf(older))?.type)
        assertEquals(null, Bowel.last(told.put("tap", "x"), listOf(item(Outbox.UNDO, "b").put("tap", "x"))))
        val hour = 3_600_000L
        assertEquals("Type 4, just now", Bowel.said(Bowel.Last(4, noon), noon))
        assertEquals("Type 4, 14 h ago", Bowel.said(Bowel.Last(4, noon), noon + 14 * hour))
        assertEquals("Type 4, 1 day ago", Bowel.said(Bowel.Last(4, noon), noon + 24 * hour))
        assertEquals("Type 4, 3.5 days ago", Bowel.said(Bowel.Last(4, noon), noon + 84 * hour))
    }

    @Test
    fun aTimeStillToComeWasYesterday() {
        val zone = java.time.ZoneId.of("America/Chicago")
        val now = java.time.Instant.parse("2026-01-02T16:00:00Z").toEpochMilli() // 10 AM
        assertEquals("2026-01-02T15:30:00Z", java.time.Instant.ofEpochMilli(Bowel.pick(9, 30, now, zone)).toString())
        assertEquals("2026-01-02T04:30:00Z", java.time.Instant.ofEpochMilli(Bowel.pick(22, 30, now, zone)).toString())
    }

    @Test
    fun waterReadsInAnyUnit() {
        assertEquals(listOf(237, 473), Water.quick(Water.OZ))
        assertEquals("8 oz of 85 oz", Water.progress(237, 2500, Water.OZ))
        assertEquals("250 ml", Water.progress(250, 0, Water.ML))
        assertEquals("0.25 L of 2.5 L", Water.progress(250, 2500, Water.L))
        assertEquals("1,250 ml", Water.amount(1250, Water.ML))
        assertEquals(750, Water.toMl(0.75, Water.L))
        assertEquals(100, Water.percent(9000, 2500))
    }
}
