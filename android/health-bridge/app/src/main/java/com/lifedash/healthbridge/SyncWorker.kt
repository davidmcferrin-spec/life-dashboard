package com.lifedash.healthbridge

import android.content.Context
import androidx.work.CoroutineWorker
import androidx.work.WorkerParameters

class SyncWorker(context: Context, params: WorkerParameters) : CoroutineWorker(context, params) {
    override suspend fun doWork(): Result {
        return try {
            BridgeSync(applicationContext).run()
            Result.success()
        } catch (_: Exception) {
            Result.retry()
        }
    }
}
