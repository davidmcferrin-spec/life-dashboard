package com.lifedash.healthbridge

/**
 * How long the dashboard has not answered. The dashboard cannot say that it is down, so the phone does, once.
 * No Android classes, so a plain test can run it.
 */
data class Silence(val first: Long, val last: Long, val count: Int, val told: Boolean) {
    fun missed(now: Long): Silence =
        // Two failures hours apart say nothing about the time between them.
        if (count == 0 || now - last > GAP_MS) Silence(now, now, 1, told) else copy(last = now, count = count + 1)

    fun due(): Boolean = !told && count >= 2 && last - first >= WAIT_MS

    companion object {
        val NONE = Silence(0, 0, 0, false)
        const val WAIT_MS = 15 * 60_000L
        private const val GAP_MS = 45 * 60_000L

        /** No answer, or an answer from whatever stands in front of a dashboard that is down. */
        fun counts(code: Int?): Boolean = code == null || code >= 500
    }
}
