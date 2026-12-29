package com.lifedash.healthbridge

import kotlin.math.roundToInt

/** Water is stored in ml. These only change how it reads. */
object Water {
    private const val ML_PER_OZ = 29.5735

    /** The two quick amounts, in ml. */
    fun quick(ounces: Boolean): List<Int> = if (ounces) listOf(toMl(8.0, true), toMl(16.0, true)) else listOf(250, 500)

    fun toMl(amount: Double, ounces: Boolean): Int = (if (ounces) amount * ML_PER_OZ else amount).roundToInt()

    fun amount(ml: Int, ounces: Boolean): String = if (ounces) "${(ml / ML_PER_OZ).roundToInt()} oz" else "$ml ml"

    fun progress(total: Int, goal: Int, ounces: Boolean): String =
        if (goal > 0) "${amount(total, ounces)} of ${amount(goal, ounces)}" else amount(total, ounces)

    fun percent(total: Int, goal: Int): Int = if (goal > 0) (total * 100 / goal).coerceIn(0, 100) else 0
}
