package com.lifedash.healthbridge

import android.Manifest
import android.app.Application
import android.app.NotificationManager
import android.content.Intent
import android.content.pm.PackageInfo
import android.content.pm.Signature
import android.content.pm.SigningInfo
import android.view.View
import android.widget.TextView
import androidx.test.core.app.ApplicationProvider
import androidx.work.testing.WorkManagerTestInitHelper
import kotlinx.coroutines.runBlocking
import okhttp3.mockwebserver.Dispatcher
import okhttp3.mockwebserver.MockResponse
import okhttp3.mockwebserver.MockWebServer
import okhttp3.mockwebserver.RecordedRequest
import okio.Buffer
import org.json.JSONArray
import org.json.JSONObject
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Assert.assertThrows
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.Robolectric
import org.robolectric.RobolectricTestRunner
import org.robolectric.Shadows.shadowOf
import org.robolectric.annotation.Config
import java.io.File
import java.security.MessageDigest

/** Finding and checking a newer build, with a pretend GitHub on this machine. */
@RunWith(RobolectricTestRunner::class)
@Config(sdk = [35])
class UpdateTest {
    private val app: Application = ApplicationProvider.getApplicationContext()
    private val server = MockWebServer()
    private val apk = ByteArray(200_000) { (it % 251).toByte() }
    private val sum = MessageDigest.getInstance("SHA-256").digest(apk).joinToString("") { "%02x".format(it) }
    private var releases = JSONArray()
    private var status = 200
    private val asked = java.util.Collections.synchronizedList(mutableListOf<RecordedRequest>())

    @Before
    fun start() {
        FakeKeyStore.install()
        WorkManagerTestInitHelper.initializeTestWorkManager(app)
        server.dispatcher = object : Dispatcher() {
            override fun dispatch(request: RecordedRequest): MockResponse {
                asked += request
                return when {
                    request.path == "/releases" -> MockResponse().setResponseCode(status).setBody(releases.toString())
                    // GitHub answers a download with a redirect to its file store.
                    request.path!!.startsWith("/files/") -> MockResponse().setResponseCode(302).setHeader("Location", server.url("/store"))
                    else -> MockResponse().setBody(Buffer().write(apk))
                }
            }
        }
        server.start()
        Updates.api = server.url("/releases").toString()
        Updates.files = server.url("/files/").toString()
    }

    @After
    fun stop() = server.shutdown()

    private fun release(tag: String, digest: String = "sha256:$sum", url: String = Updates.files + "a.apk") = JSONObject()
        .put("tag_name", tag).put("draft", false).put("prerelease", false)
        .put("assets", JSONArray().put(JSONObject().put("name", "app-release.apk").put("browser_download_url", url).put("digest", digest)))

    private fun signed(code: Long, key: String, name: String = app.packageName) = PackageInfo().apply {
        packageName = name
        longVersionCode = code
        signingInfo = SigningInfo()
        shadowOf(signingInfo).setSignatures(arrayOf(Signature(key)))
    }

    private fun arrives(info: PackageInfo) {
        shadowOf(app.packageManager).getInternalMutablePackageInfo(app.packageName).signingInfo = signed(1, "aa").signingInfo
        shadowOf(app.packageManager).setPackageArchiveInfo(File(app.cacheDir, "updates/57.apk").path, info)
    }

    @Test
    fun theHighestBuildAboveThisOneIsPicked() {
        val list = JSONArray().put(release("health-bridge-v2.1.0-9")).put(release("health-bridge-v2.2.0-57")).put(release("health-bridge-v2.10.0-30"))
            .put(release("health-bridge-0123abcd")).put(release("v9.0.0-99")).put(release("health-bridge-v3.0.0-98").put("draft", true))
            .put(release("health-bridge-v3.0.0-99", url = "https://elsewhere.example.com/a.apk")).put(release("health-bridge-v3.0.0-97").put("assets", JSONArray()))
        assertEquals("2.2.0", Release.newest(list, 4, Updates.files)?.name)
        assertEquals(57L, Release.newest(list, 4, Updates.files)?.code)
        assertNull(Release.newest(list, 57, Updates.files))
    }

    @Test
    fun aNewBuildShowsACardAndOneNotification() = runBlocking {
        shadowOf(app).grantPermissions(Manifest.permission.POST_NOTIFICATIONS)
        releases.put(release("health-bridge-v2.2.0-57"))
        assertEquals("", Updates.check(app))
        Updates.check(app)
        assertEquals("The page is read twice a day.", 1, asked.size)
        assertNull(asked[0].getHeader("Authorization"))
        assertEquals("life-dashboard-app", asked[0].getHeader("User-Agent"))
        Updates.tell(app)
        Updates.tell(app)
        val notes = app.getSystemService(NotificationManager::class.java)
        assertEquals(1, notes.activeNotifications.size)
        notes.cancelAll()
        Updates.tell(app)
        assertEquals(0, notes.activeNotifications.size)
        val activity = Robolectric.buildActivity(MainActivity::class.java).setup().get()
        assertEquals(View.VISIBLE, activity.findViewById<View>(R.id.update_card).visibility)
        assertEquals("Version 2.2.0 is ready", activity.findViewById<TextView>(R.id.update_title).text.toString())
    }

    @Test
    fun noAnswerKeepsWhatWasFoundAndSaysSo() = runBlocking {
        releases.put(release("health-bridge-v2.2.0-57"))
        Updates.check(app)
        status = 403
        assertTrue(Updates.check(app, now = true).isNotBlank())
        assertEquals(57L, Updates.waiting(app)?.code)
        status = 200
        releases = JSONArray()
        assertEquals("", Updates.check(app, now = true))
        assertNull(Updates.waiting(app))
    }

    @Test
    fun aGoodDownloadOpensTheInstaller() = runBlocking {
        arrives(signed(57, "aa"))
        val file = Updates.download(app, Release("2.2.0", 57, Updates.files + "a.apk", sum))
        assertTrue(file.readBytes().contentEquals(apk))
        val intent = Updates.installer(app, file)
        assertEquals("content", intent.data?.scheme)
        assertTrue(intent.flags and Intent.FLAG_GRANT_READ_URI_PERMISSION != 0)
        val before = asked.size
        Updates.download(app, Release("2.2.0", 57, Updates.files + "a.apk", sum))
        assertEquals("A file that is here already is not fetched again.", before, asked.size)
    }

    @Test
    fun aFileThatIsNotThisAppIsDeleted() {
        fun refused(info: PackageInfo?, digest: String = sum): String {
            if (info != null) arrives(info)
            val error = assertThrows(UpdateRefused::class.java) {
                runBlocking { Updates.download(app, Release("2.2.0", 57, Updates.files + "a.apk", digest)) }
            }
            assertEquals(0, File(app.cacheDir, "updates").listFiles().orEmpty().size)
            return error.message.orEmpty()
        }
        val damaged = app.getString(R.string.update_damaged)
        assertEquals(damaged, refused(null, "0".repeat(64)))
        assertEquals(damaged, refused(signed(57, "aa", "com.example.other")))
        assertEquals(damaged, refused(signed(56, "aa")))
        assertEquals(app.getString(R.string.update_other_key), refused(signed(57, "bb")))
    }

    @Test
    fun theButtonAsksForPermissionFirst() = runBlocking {
        releases.put(release("health-bridge-v2.2.0-57"))
        Updates.check(app)
        shadowOf(app.packageManager).setCanRequestPackageInstalls(false)
        val activity = Robolectric.buildActivity(MainActivity::class.java).setup().get()
        activity.findViewById<View>(R.id.update_button).performClick()
        assertEquals(android.provider.Settings.ACTION_MANAGE_UNKNOWN_APP_SOURCES, shadowOf(activity).nextStartedActivity.action)
        assertTrue(asked.none { it.path!!.startsWith("/files/") })
    }
}
