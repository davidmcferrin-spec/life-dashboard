package com.lifedash.healthbridge

import android.content.ContentResolver
import android.content.Intent
import android.graphics.Bitmap
import android.graphics.ImageDecoder
import android.net.Uri
import android.os.Bundle
import android.view.View
import android.widget.EditText
import android.widget.ImageView
import android.widget.TextView
import android.widget.Toast
import androidx.appcompat.app.AppCompatActivity
import androidx.core.content.IntentCompat
import androidx.lifecycle.lifecycleScope
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.launch
import kotlinx.coroutines.withContext
import java.io.File
import java.io.IOException
import java.util.UUID

/** Something shared from another app. It becomes a vault note, a todo, or things to buy. */
class ShareActivity : AppCompatActivity() {
    private var photo: Bitmap? = null
    private var saving = false

    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)
        setContentView(R.layout.activity_share)
        Insets.pad(findViewById(R.id.scroll))
        val store = SettingsStore(this)
        if (store.baseUrl.isBlank() || store.token.isBlank()) {
            Toast.makeText(this, R.string.setup_title, Toast.LENGTH_LONG).show()
            startActivity(Intent(this, MainActivity::class.java))
            finish()
            return
        }
        val uri = IntentCompat.getParcelableExtra(intent, Intent.EXTRA_STREAM, Uri::class.java)
        if (savedInstanceState == null) {
            field().setText(Lists.shared(intent.getStringExtra(Intent.EXTRA_SUBJECT), intent.getStringExtra(Intent.EXTRA_TEXT)))
        }
        findViewById<View>(R.id.back).setOnClickListener { finish() }
        findViewById<View>(R.id.share_note).setOnClickListener { note() }
        findViewById<View>(R.id.share_todo).setOnClickListener { line(Lists.TODO) }
        findViewById<View>(R.id.share_shopping).setOnClickListener { line(Lists.SHOPPING) }
        // A photo goes to the vault. The lists hold words only.
        listOf(R.id.share_todo, R.id.share_shopping).forEach { findViewById<View>(it).visibility = if (uri == null) View.VISIBLE else View.GONE }
        if (uri != null) open(uri)
    }

    private fun open(uri: Uri) {
        val button = findViewById<View>(R.id.share_note)
        button.isEnabled = false
        lifecycleScope.launch {
            photo = withContext(Dispatchers.IO) { decode(uri) }
            val shown = findViewById<ImageView>(R.id.share_photo)
            photo?.let {
                shown.setImageBitmap(it)
                shown.visibility = View.VISIBLE
            } ?: problem(R.string.share_no_photo)
            button.isEnabled = photo != null
        }
    }

    /** Only what another app hands over. A path, or this app's own files, could be used to read what is private here. */
    private fun decode(uri: Uri): Bitmap? {
        if (uri.scheme != ContentResolver.SCHEME_CONTENT || uri.authority.orEmpty().startsWith(packageName)) return null
        return try {
            ImageDecoder.decodeBitmap(ImageDecoder.createSource(contentResolver, uri)) { decoder, info, _ ->
                decoder.allocator = ImageDecoder.ALLOCATOR_SOFTWARE
                val longest = maxOf(info.size.width, info.size.height)
                if (longest > LONGEST) {
                    decoder.setTargetSize((info.size.width * LONGEST / longest).coerceAtLeast(1), (info.size.height * LONGEST / longest).coerceAtLeast(1))
                }
            }
        } catch (_: IOException) {
            null
        } catch (_: SecurityException) {
            null
        }
    }

    private fun note() {
        val text = field().text.toString().trim()
        val picture = photo
        if (text.isEmpty() && picture == null) return problem(R.string.share_empty)
        if (saving) return
        saving = true
        lifecycleScope.launch {
            val name = try {
                picture?.let { withContext(Dispatchers.IO) { keep(it) } }
            } catch (_: IOException) {
                saving = false
                return@launch problem(R.string.share_no_room)
            }
            Dash.share(this@ShareActivity, text, name)
            done(R.string.share_noted)
        }
    }

    private fun line(which: String) {
        val text = field().text.toString().trim()
        if (text.isEmpty()) return problem(R.string.share_empty)
        if (which == Lists.TODO) Dash.addLine(this, which, text) else Lists.things(text).forEach { Dash.addLine(this, which, it) }
        done(if (which == Lists.TODO) R.string.share_todo_done else R.string.share_shopping_done)
    }

    /** The photo has to outlast this screen, since it may be sent hours later. */
    private fun keep(picture: Bitmap): String {
        val name = UUID.randomUUID().toString() + ".jpg"
        val file = File(Dash.photos(this), name)
        try {
            file.outputStream().use { if (!picture.compress(Bitmap.CompressFormat.JPEG, 82, it)) throw IOException("not written") }
        } catch (error: IOException) {
            file.delete()
            throw error
        }
        return name
    }

    private fun done(text: Int) {
        Toast.makeText(this, text, Toast.LENGTH_SHORT).show()
        finish()
    }

    private fun problem(text: Int) = findViewById<TextView>(R.id.share_problem).run {
        setText(text)
        visibility = View.VISIBLE
    }

    private fun field(): EditText = findViewById(R.id.share_text)

    private companion object {
        const val LONGEST = 1600
    }
}
