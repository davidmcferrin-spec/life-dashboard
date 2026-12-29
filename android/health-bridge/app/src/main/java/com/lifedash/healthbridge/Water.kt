package com.lifedash.healthbridge

import java.util.Locale
import kotlin.math.roundToInt

/** Water is stored in ml. The dashboard picks the unit it shows in: oz, ml, or l. */
object Water {
    const val OZ = "oz"
    const val ML = "ml"
    const val L = "l"

    private val mlPer = mapOf(OZ to 29.5735, ML to 1.0, L to 1000.0)

    fun known(unit: String): Boolean = unit in mlPer

    fun label(unit: String): String = if (unit == L) "L" else unit

    /** The two quick amounts, in ml. */
    fun quick(unit: String): List<Int> = if (unit == OZ) listOf(toMl(8.0, OZ), toMl(16.0, OZ)) else listOf(250, 500)

    fun toMl(amount: Double, unit: String): Int = (amount * mlPer.getValue(unit)).roundToInt()

    fun amount(ml: Int, unit: String): String {
        val value = ml / mlPer.getValue(unit)
        val number = if (unit == L) {
            String.format(Locale.US, "%.2f", value).trimEnd('0').trimEnd('.')
        } else {
            String.format(Locale.US, "%,d", value.roundToInt())
        }
        return "$number ${label(unit)}"
    }

    fun progress(total: Int, goal: Int, unit: String): String =
        if (goal > 0) "${amount(total, unit)} of ${amount(goal, unit)}" else amount(total, unit)

    fun percent(total: Int, goal: Int): Int = if (goal > 0) (total * 100 / goal).coerceIn(0, 100) else 0
}
