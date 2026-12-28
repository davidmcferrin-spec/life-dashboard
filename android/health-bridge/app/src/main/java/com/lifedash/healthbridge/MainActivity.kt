package com.lifedash.healthbridge

import android.os.Bundle
import android.widget.Button
import android.widget.EditText
import android.widget.TextView
import androidx.appcompat.app.AppCompatActivity
import androidx.health.connect.client.PermissionController
import androidx.lifecycle.lifecycleScope
import androidx.work.Constraints
import androidx.work.ExistingPeriodicWorkPolicy
import androidx.work.NetworkType
import androidx.work.PeriodicWorkRequestBuilder
import androidx.work.WorkManager
import kotlinx.coroutines.launch
import java.util.concurrent.TimeUnit

class MainActivity : AppCompatActivity() {
    private val store by lazy { SettingsStore(this) }
    private val permissionRequest = registerForActivityResult(
        PermissionController.createRequestPermissionResultContract()
    ) { granted ->
        val wanted = BridgeSync.permissions(this)
        val grantedCount = wanted.count { granted.contains(it) }
        show("Health Connect permissions granted: $grantedCount/${wanted.size}.")
    }

    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)
        setContentView(R.layout.activity_main)
        val url = findViewById<EditText>(R.id.base_url)
        val token = findViewById<EditText>(R.id.token)
        val accessId = findViewById<EditText>(R.id.access_client_id)
        val accessSecret = findViewById<EditText>(R.id.access_client_secret)
        val interval = findViewById<EditText>(R.id.interval)
        url.setText(store.baseUrl)
        token.setText(store.token)
        accessId.setText(store.accessClientId)
        accessSecret.setText(store.accessClientSecret)
        interval.setText(store.intervalMinutes.toString())
        show(store.statusText())

        findViewById<Button>(R.id.save).setOnClickListener {
            val base = SettingsStore.normalizedHttps(url.text.toString())
            if (base == null) {
                show("The dashboard URL must start with https://")
                return@setOnClickListener
            }
            val minutes = interval.text.toString().toIntOrNull() ?: 60
            store.baseUrl = base
            store.token = token.text.toString()
            store.accessClientId = accessId.text.toString()
            store.accessClientSecret = accessSecret.text.toString()
            store.intervalMinutes = minutes
            url.setText(base)
            schedule(store.intervalMinutes.toLong())
            show("Saved.\n" + store.statusText())
        }
        findViewById<Button>(R.id.permissions).setOnClickListener {
            permissionRequest.launch(BridgeSync.permissions(this))
        }
        findViewById<Button>(R.id.sync).setOnClickListener { button ->
            button.isEnabled = false
            lifecycleScope.launch {
                try {
                    BridgeSync(this@MainActivity).run()
                    show(store.statusText())
                } catch (error: Exception) {
                    val detail = error.message
                    store.remember(if (detail.isNullOrBlank()) error.javaClass.simpleName else detail, "")
                    show(store.statusText())
                } finally {
                    button.isEnabled = true
                }
            }
        }
    }

    private fun schedule(minutes: Long) {
        val request = PeriodicWorkRequestBuilder<SyncWorker>(minutes, TimeUnit.MINUTES)
            .setConstraints(Constraints.Builder().setRequiredNetworkType(NetworkType.CONNECTED).build())
            .build()
        WorkManager.getInstance(this).enqueueUniquePeriodicWork(
            "health-bridge-sync",
            ExistingPeriodicWorkPolicy.UPDATE,
            request,
        )
    }

    private fun show(text: String) {
        findViewById<TextView>(R.id.status).text = text
    }
}
