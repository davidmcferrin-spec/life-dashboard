package com.lifedash.healthbridge

import android.Manifest
import android.annotation.SuppressLint
import android.content.Context
import android.content.pm.PackageManager
import android.location.Location
import android.location.LocationManager
import android.os.Build
import android.os.CancellationSignal
import androidx.core.content.ContextCompat
import androidx.core.location.LocationManagerCompat
import androidx.work.CoroutineWorker
import androidx.work.ExistingWorkPolicy
import androidx.work.OneTimeWorkRequestBuilder
import androidx.work.OutOfQuotaPolicy
import androidx.work.WorkManager
import androidx.work.WorkerParameters
import kotlinx.coroutines.suspendCancellableCoroutine
import kotlinx.coroutines.withTimeoutOrNull
import org.json.JSONObject
import java.time.Instant
import kotlin.coroutines.resume

/** Tells the dashboard where this phone is, when the person turned that on. It is off until then. */
object Where {
    /** Minutes between two reports. The first one is off. */
    val CHOICES = listOf(0, 60, 30, 15)
    val FOREGROUND = arrayOf(Manifest.permission.ACCESS_FINE_LOCATION, Manifest.permission.ACCESS_COARSE_LOCATION)
    private const val EARLY_MS = 5 * 60_000L
    private const val WAIT_MS = 25_000L
    private const val STALE_MS = 15 * 60_000L

    fun allowed(context: Context): Boolean = FOREGROUND.any { granted(context, it) }

    /** Android 9 has no separate permission for this. */
    fun allowedAlways(context: Context): Boolean =
        allowed(context) && (Build.VERSION.SDK_INT < 29 || granted(context, Manifest.permission.ACCESS_BACKGROUND_LOCATION))

    private fun granted(context: Context, name: String) = ContextCompat.checkSelfPermission(context, name) == PackageManager.PERMISSION_GRANTED

    /** Called about every 10 minutes. The next look can come late, so one that is nearly due counts as due. */
    fun due(every: Int, last: Long, now: Long): Boolean = every > 0 && (now < last || now - last >= every * 60_000L - EARLY_MS)

    fun tick(context: Context, now: Boolean = false) {
        val state = PhoneState(context)
        if (state.whereEvery == 0 || !allowedAlways(context)) return
        if (!now && !due(state.whereEvery, state.whereAt, System.currentTimeMillis())) return
        val request = OneTimeWorkRequestBuilder<WhereWorker>()
        if (Build.VERSION.SDK_INT >= 31) request.setExpedited(OutOfQuotaPolicy.RUN_AS_NON_EXPEDITED_WORK_REQUEST)
        // No network is needed to know the place. The report waits in the outbox.
        WorkManager.getInstance(context).enqueueUniqueWork("dash-where", ExistingWorkPolicy.KEEP, request.build())
    }

    @SuppressLint("MissingPermission")
    suspend fun read(context: Context): Location? {
        val manager = context.getSystemService(LocationManager::class.java)
        val providers = (if (Build.VERSION.SDK_INT >= 31) listOf(LocationManager.FUSED_PROVIDER) else emptyList()) +
            listOf(LocationManager.NETWORK_PROVIDER, LocationManager.GPS_PROVIDER)
        val usable = providers.filter { it in manager.allProviders && manager.isProviderEnabled(it) }
        return try {
            usable.firstNotNullOfOrNull { current(context, manager, it) }
                ?: usable.mapNotNull { manager.getLastKnownLocation(it) }.maxByOrNull { it.time }?.takeIf { System.currentTimeMillis() - it.time < STALE_MS }
        } catch (_: SecurityException) {
            null
        }
    }

    @SuppressLint("MissingPermission")
    private suspend fun current(context: Context, manager: LocationManager, provider: String): Location? = withTimeoutOrNull(WAIT_MS) {
        suspendCancellableCoroutine { waiting ->
            val stop = CancellationSignal()
            waiting.invokeOnCancellation { stop.cancel() }
            LocationManagerCompat.getCurrentLocation(manager, provider, stop, ContextCompat.getMainExecutor(context)) { found ->
                if (waiting.isActive) waiting.resume(found)
            }
        }
    }

    fun point(latitude: Double, longitude: Double, accuracy: Float, at: Long): JSONObject =
        JSONObject().put("latitude", latitude).put("longitude", longitude).put("accuracy_m", Math.round(accuracy)).put("at", Instant.ofEpochMilli(at).toString())
}

class WhereWorker(context: Context, params: WorkerParameters) : CoroutineWorker(context, params) {
    override suspend fun doWork(): Result {
        val state = PhoneState(applicationContext)
        if (state.whereEvery == 0 || !Where.allowedAlways(applicationContext)) return Result.success()
        val found = Where.read(applicationContext)
        state.whereFound = found != null
        // With location off there is nothing to say. The next look is about 10 minutes away.
        if (found == null) return Result.success()
        state.whereAt = System.currentTimeMillis()
        Dash.addPlace(applicationContext, Where.point(found.latitude, found.longitude, if (found.hasAccuracy()) found.accuracy else 0f, found.time))
        return Result.success()
    }
}
