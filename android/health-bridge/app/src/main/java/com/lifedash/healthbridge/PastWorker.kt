package com.lifedash.healthbridge

import android.content.Context
import androidx.work.BackoffPolicy
import androidx.work.Constraints
import androidx.work.CoroutineWorker
import androidx.work.ExistingWorkPolicy
import androidx.work.NetworkType
import androidx.work.OneTimeWorkRequestBuilder
import androidx.work.WorkManager
import androidx.work.WorkerParameters
import kotlinx.coroutines.CancellationException
import java.time.LocalDate
import java.util.concurrent.TimeUnit

/** Loads the older health data, month by month. It goes on with the app closed, and after a restart. */
class PastWorker(context: Context, params: WorkerParameters) : CoroutineWorker(context, params) {
    override suspend fun doWork(): Result {
        val state = PhoneState(applicationContext)
        val until = System.currentTimeMillis() + TURN_MS
        while (state.past.state == Past.RUNNING) {
            try {
                BridgeSync(applicationContext).older(state)
            } catch (error: CancellationException) {
                throw error
            } catch (error: Exception) {
                state.movePast { it.failed(error.message?.ifBlank { null } ?: error.javaClass.simpleName) }
                // Health Connect limits how much is read in 15 minutes, so each wait is longer than the last.
                return if (state.past.state == Past.RUNNING) Result.retry() else Result.success()
            }
            // Android ends a job after 10 minutes. The next one goes on from here.
            if (state.past.state == Past.RUNNING && System.currentTimeMillis() > until) {
                enqueue(applicationContext, ExistingWorkPolicy.APPEND_OR_REPLACE)
                break
            }
        }
        return Result.success()
    }

    companion object {
        private const val NAME = "health-past"
        private const val TURN_MS = 8 * 60_000L

        /** From the beginning, or on from where it stopped. */
        fun start(context: Context) {
            val state = PhoneState(context)
            val past = state.past
            state.past = if (past.state == Past.PAUSED || past.state == Past.STOPPED) past.copy(state = Past.RUNNING, tries = 0, why = "") else Past.start(LocalDate.now(), past.reached)
            enqueue(context, ExistingWorkPolicy.REPLACE)
        }

        fun stop(context: Context) {
            PhoneState(context).movePast { it.copy(state = Past.STOPPED, why = "") }
            WorkManager.getInstance(context).cancelUniqueWork(NAME)
        }

        /** Older records changed. They are too far back for the normal sync. */
        fun again(context: Context, oldest: LocalDate, newest: LocalDate) {
            val state = PhoneState(context)
            state.past = state.past.again(oldest, newest)
            resume(context)
        }

        /** Android can drop a job, such as after a forced stop. */
        fun resume(context: Context) {
            if (PhoneState(context).past.state == Past.RUNNING) enqueue(context, ExistingWorkPolicy.KEEP)
        }

        private fun enqueue(context: Context, policy: ExistingWorkPolicy) {
            val request = OneTimeWorkRequestBuilder<PastWorker>()
                .setConstraints(Constraints.Builder().setRequiredNetworkType(NetworkType.CONNECTED).build())
                .setBackoffCriteria(BackoffPolicy.EXPONENTIAL, 1, TimeUnit.MINUTES)
                .build()
            WorkManager.getInstance(context).enqueueUniqueWork(NAME, policy, request)
        }
    }
}
