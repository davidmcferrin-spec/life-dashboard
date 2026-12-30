package com.lifedash.healthbridge

/**
 * Whether Android lets this app look for alerts while it is closed.
 * No Android classes, so a plain test can run it.
 */
enum class Awake {
    /** Nothing stands in the way. */
    FREE,

    /** Android may put its checks off. */
    SAVING,

    /** Android stops them. Only its page for this app changes that. */
    STOPPED,

    /** Nothing stands in the way that Android tells of, and a check was still held back. Samsung's sleeping apps do that. */
    HELD;

    companion object {
        /** A sleeping phone runs a check a few minutes late. This is far more than that. */
        const val LATE_MS = 30 * 60_000L
        private const val DAY_MS = 24 * 60 * 60_000L

        /** A check that was due and had not run by now. Zero is none due. */
        fun late(due: Long, now: Long): Boolean = due > 0 && now - due > LATE_MS

        fun of(stopped: Boolean, exempt: Boolean, heldAt: Long, now: Long): Awake = when {
            stopped -> STOPPED
            !exempt -> SAVING
            heldAt > 0 && now - heldAt < DAY_MS -> HELD
            else -> FREE
        }
    }
}
