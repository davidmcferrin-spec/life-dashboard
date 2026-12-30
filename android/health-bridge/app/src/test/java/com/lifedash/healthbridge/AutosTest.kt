package com.lifedash.healthbridge

import org.json.JSONArray
import org.json.JSONObject
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test

class AutosTest {
    private fun run(status: String, vararg results: JSONObject) =
        Autos.outcome(JSONObject().put("run", JSONObject().put("status", status).put("results", JSONArray(results.toList()))), 5)

    @Test
    fun anOlderDashboardHasNone() {
        assertNull(Autos.fromAnswer(JSONObject()))
        assertEquals(emptyList<Auto>(), Autos.fromAnswer(JSONObject().put("automations", JSONArray())))
        // One that does not say whether it asks is treated as one that does.
        assertTrue(Autos.list(JSONArray().put(JSONObject().put("id", 1).put("name", "A"))).single().asks)
    }

    @Test
    fun aRunSaysHowItWent() {
        assertEquals(AutoRun(5, AutoRun.DONE, ""), run("done"))
        assertEquals(AutoRun(5, AutoRun.STARTED, ""), run("waiting"))
        val fine = JSONObject().put("ok", true).put("error", "").put("note", "")
        assertEquals(AutoRun(5, AutoRun.FAILED, "No answer"), run("failed", fine, JSONObject().put("ok", false).put("error", "No answer")))
        assertEquals(AutoRun.STARTED, Autos.outcome(JSONObject().put("again", true).put("run", JSONObject.NULL), 5).state)
    }

    @Test
    fun anOldResultIsNotShown() {
        assertTrue(AutoRun(0, AutoRun.DONE, "").shown(60_000))
        assertFalse(AutoRun(0, AutoRun.DONE, "").shown(11 * 60_000))
        // Android can stop the worker, and the button has to come back.
        assertFalse(AutoRun(0, AutoRun.GOING, "").going(4 * 60_000))
    }
}
