/**
 * Header command bar. Voice and typed questions both post to /api/v1/assist/ask.
 */
(function () {
    'use strict';

    var panel = document.getElementById('assist-panel');
    var openBtn = document.getElementById('assist-open');
    var form = document.getElementById('assist-form-bar');
    var input = document.getElementById('assist-text');
    var mic = document.getElementById('assist-mic');
    var answer = document.getElementById('assist-answer');
    var meta = document.getElementById('assist-meta');
    if (!panel || !form || !input) {
        return;
    }

    var voice = { stt_prefer: 'browser', tts_configured: false, stt_configured: false };
    var recorder = null;
    var wantClip = false;
    var chunks = [];
    var recognition = null;
    var holding = false;
    var listenMode = 'browser';

    function csrf() {
        return typeof getCsrfToken === 'function' ? getCsrfToken() : '';
    }

    function plan() {
        var speech = window.AssistSpeech;
        return speech ? speech.plan(voice) : { listen: 'browser', speak: 'browser', ask: '/api/v1/assist/ask' };
    }

    function setOpen(on) {
        panel.hidden = !on;
        if (openBtn) {
            openBtn.setAttribute('aria-expanded', on ? 'true' : 'false');
        }
        if (on) {
            input.focus();
        }
    }

    function show(text, detail) {
        answer.textContent = text || '';
        meta.textContent = detail || '';
    }

    function speakOn() {
        var box = document.getElementById('assist-speak');
        return !!(box && box.checked);
    }

    function detailOf(body) {
        if (!body) {
            return '';
        }
        if (body.route === 'shortcut' && body.shortcut) {
            return 'Shortcut';
        }
        if (body.provider && body.fallback_reason) {
            return body.provider + ' after ' + body.fallback_reason;
        }
        if (body.provider) {
            return body.provider;
        }
        if (body.fallback_reason) {
            return body.fallback_reason;
        }
        return '';
    }

    function speakBrowser(text) {
        if (!text || !window.speechSynthesis) {
            return;
        }
        window.speechSynthesis.cancel();
        window.speechSynthesis.speak(new SpeechSynthesisUtterance(text));
    }

    function speak(text) {
        var choice = plan();
        if (choice.speak !== 'local') {
            speakBrowser(text);
            return;
        }
        fetch('/api/v1/assist/speak', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrf() },
            body: JSON.stringify({ text: text }),
        }).then(function (res) {
            return res.json();
        }).then(function (body) {
            if (!body || body.engine !== 'local' || !body.audio_base64) {
                speakBrowser(text);
                return;
            }
            var audio = new Audio('data:' + (body.mime || 'audio/wav') + ';base64,' + body.audio_base64);
            audio.play().catch(function () {
                speakBrowser(text);
            });
        }).catch(function () {
            speakBrowser(text);
        });
    }

    function ask(text, channel) {
        var trimmed = (text || '').trim();
        if (!trimmed) {
            return;
        }
        show('Working…', '');
        setOpen(true);
        fetch(plan().ask, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrf() },
            body: JSON.stringify({ text: trimmed, channel: channel }),
        }).then(function (res) {
            return res.json().then(function (body) {
                return { ok: res.ok, body: body };
            });
        }).then(function (result) {
            var body = result.body || {};
            if (!result.ok) {
                show(body.error || 'The request failed.', '');
                return;
            }
            show(body.text || '', detailOf(body));
            if (body.text && window.AssistSpeech && window.AssistSpeech.speaks(channel, speakOn())) {
                speak(body.text);
            }
        }).catch(function () {
            show('The request failed.', '');
        });
    }

    function browserListen() {
        var Rec = window.SpeechRecognition || window.webkitSpeechRecognition;
        if (!Rec) {
            return false;
        }
        if (!recognition) {
            recognition = new Rec();
            recognition.continuous = false;
            recognition.interimResults = false;
            recognition.onresult = function (event) {
                var said = event.results && event.results[0] && event.results[0][0] ? event.results[0][0].transcript : '';
                if (said) {
                    input.value = said;
                    ask(said, 'voice');
                }
            };
            recognition.onerror = function () {
                if (holding) {
                    show('Speech recognition is not available in this browser.', '');
                }
            };
        }
        try {
            recognition.start();
            return true;
        } catch (e) {
            return false;
        }
    }

    function stopBrowser() {
        if (recognition) {
            recognition.stop();
        }
    }

    function startRecorder() {
        if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) {
            show('This browser cannot record audio.', '');
            return;
        }
        wantClip = true;
        navigator.mediaDevices.getUserMedia({ audio: true }).then(function (stream) {
            if (!wantClip) {
                stream.getTracks().forEach(function (track) { track.stop(); });
                return;
            }
            chunks = [];
            recorder = new MediaRecorder(stream);
            recorder.ondataavailable = function (event) {
                if (event.data && event.data.size) {
                    chunks.push(event.data);
                }
            };
            recorder.onstop = function () {
                stream.getTracks().forEach(function (track) { track.stop(); });
                var blob = new Blob(chunks, { type: recorder.mimeType || 'audio/webm' });
                var data = new FormData();
                data.append('audio', blob, 'clip.webm');
                fetch('/api/v1/assist/transcribe', {
                    method: 'POST',
                    headers: { 'X-CSRF-Token': csrf() },
                    body: data,
                }).then(function (res) {
                    return res.json().then(function (body) {
                        return { ok: res.ok, body: body };
                    });
                }).then(function (result) {
                    if (!result.ok || !result.body || !result.body.text) {
                        show((result.body && result.body.error) || 'Speech was not transcribed.', '');
                        return;
                    }
                    input.value = result.body.text;
                    ask(result.body.text, 'voice');
                }).catch(function () {
                    show('Speech was not transcribed.', '');
                });
            };
            recorder.start();
        }).catch(function () {
            show('Microphone permission was denied.', '');
        });
    }

    function stopRecorder() {
        wantClip = false;
        if (recorder && recorder.state === 'recording') {
            recorder.stop();
        }
    }

    if (openBtn) {
        openBtn.addEventListener('click', function () {
            setOpen(panel.hidden);
        });
    }

    var replay = document.getElementById('assist-replay');
    if (replay) {
        replay.addEventListener('click', function () {
            speak(answer.textContent);
        });
    }

    var speakToggle = document.getElementById('assist-speak');
    if (speakToggle) {
        speakToggle.checked = window.localStorage && localStorage.getItem('lifedash-assist-speak') === '1';
        speakToggle.addEventListener('change', function () {
            if (window.localStorage) {
                localStorage.setItem('lifedash-assist-speak', speakToggle.checked ? '1' : '0');
            }
        });
    }

    form.addEventListener('submit', function (event) {
        event.preventDefault();
        ask(input.value, 'command');
    });

    if (mic) {
        mic.addEventListener('pointerdown', function (event) {
            event.preventDefault();
            holding = true;
            mic.setAttribute('aria-pressed', 'true');
            if (mic.setPointerCapture) {
                mic.setPointerCapture(event.pointerId);
            }
            listenMode = plan().listen === 'server' || !browserListen() ? 'server' : 'browser';
            if (listenMode === 'server') {
                startRecorder();
            }
        });
        var release = function () {
            if (!holding) {
                return;
            }
            holding = false;
            mic.setAttribute('aria-pressed', 'false');
            if (listenMode === 'server') {
                stopRecorder();
            } else {
                stopBrowser();
            }
        };
        mic.addEventListener('pointerup', release);
        mic.addEventListener('pointercancel', release);
    }

    document.addEventListener('keydown', function (event) {
        if (!(event.metaKey || event.ctrlKey) || event.key.toLowerCase() !== 'j') {
            return;
        }
        var tag = event.target && event.target.tagName;
        if (tag === 'INPUT' || tag === 'TEXTAREA' || (event.target && event.target.isContentEditable)) {
            return;
        }
        event.preventDefault();
        setOpen(true);
    });

    fetch('/api/v1/assist/voice', { headers: { Accept: 'application/json' } })
        .then(function (res) { return res.ok ? res.json() : null; })
        .then(function (body) {
            if (body) {
                voice = body;
            }
        })
        .catch(function () {});
})();
