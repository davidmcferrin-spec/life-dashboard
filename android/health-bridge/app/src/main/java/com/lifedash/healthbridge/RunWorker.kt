package com.lifedash.healthbridge

import android.content.Context
import android.os.Build
import androidx.work.CoroutineWorker
import androidx.work.ExistingWorkPolicy
import androidx.work.OneTimeWorkRequestBuilder
import androidx.work.OutOfQuotaPolicy
import androidx.work.WorkManager
import androidx.work.WorkerParameters
import androidx.work.workDataOf
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.delay
import kotlinx.coroutines.withContext
import java.io.IOException
import java.net.ConnectException
import java.net.UnknownHostException
import java.util.UUID

/**
 * Runs one automation on the dashboard. It does not wait in the outbox: it runs now, or it says that it did not.
 * Both tries carry one id, so the dashboard runs it once.
 */
class RunWorker(context: Context, params: WorkerParameters) : CoroutineWorker(context, params) {
    override suspend fun doWork(): Result = withContext(Dispatchers.IO) {
        val app = applicationContext
        val state = PhoneState(app)
        val id = inputData.getLong(ID, 0)
        val late = System.currentTimeMillis() - inputData.getLong(AT, 0) !in 0 until Autos.LIFE_MS
        val run = when {
            !late -> ask(id)
            // Android stopped an earlier try, which may have got there.
            runAttemptCount > 0 -> failed(app.getString(R.string.auto_unknown))
            else -> failed(app.getString(R.string.auto_late))
        }
        state.saveRun(id, run)
        Widgets.update(app)
        // The app's pages show the reason. A widget has no room for it.
        if (run.state == AutoRun.FAILED && inputData.getBoolean(WIDGET, false)) {
            Notes.notRun(app, inputData.getString(NAME).orEmpty(), run.said)
        }
        // It may have added a todo or started a timer, and a refusal means that the list here is old.
        Dash.sendSoon(app)
        Result.success()
    }

    private suspend fun ask(id: Long): AutoRun {
        val api = DashboardApi(SettingsStore(applicationContext))
        var reached = false
        repeat(TRIES) { turn ->
            if (turn > 0) delay(AGAIN_MS)
            try {
                return Autos.outcome(api.run(id, inputData.getString(UID).orEmpty(), inputData.getBoolean(SURE, false)), System.currentTimeMillis())
            } catch (error: ApiException) {
                if (error.code < 500) return failed(error.message.orEmpty())
                reached = true
            } catch (error: IOException) {
                if (error !is ConnectException && error !is UnknownHostException) reached = true
            }
        }
        return failed(applicationContext.getString(if (reached) R.string.auto_unknown else R.string.auto_unreached))
    }

    private fun failed(why: String) = AutoRun(System.currentTimeMillis(), AutoRun.FAILED, why)

    companion object {
        private const val ID = "id"
        private const val NAME = "name"
        private const val UID = "uid"
        private const val AT = "at"
        private const val SURE = "sure"
        private const val WIDGET = "widget"
        private const val TRIES = 2
        private const val AGAIN_MS = 2_000L

        /** sure means that the person saw the steps and said yes. A second tap while it runs does nothing. */
        fun start(context: Context, auto: Auto, sure: Boolean, widget: Boolean) {
            val now = System.currentTimeMillis()
            if (!PhoneState(context).claimRun(auto.id, now)) return
            val request = OneTimeWorkRequestBuilder<RunWorker>().setInputData(
                workDataOf(ID to auto.id, NAME to auto.name, UID to UUID.randomUUID().toString(), AT to now, SURE to sure, WIDGET to widget),
            )
            if (Build.VERSION.SDK_INT >= 31) request.setExpedited(OutOfQuotaPolicy.RUN_AS_NON_EXPEDITED_WORK_REQUEST)
            WorkManager.getInstance(context).enqueueUniqueWork("dash-run-${auto.id}", ExistingWorkPolicy.REPLACE, request.build())
            Widgets.update(context)
        }
    }
}
