@php
    $soundConfig = $config ?? config('pos_sounds', []);
@endphp

<script data-navigate-once>
    (() => {
        const initialConfig = @js($soundConfig);

        if (window.PosSoundEngine) {
            window.PosSoundEngine.configure(initialConfig);
            return;
        }

        const AudioCtx = window.AudioContext || window.webkitAudioContext;
        const bufferCache = new Map();
        const pendingBufferLoads = new Map();
        const lastPlayedAt = new Map();

        let config = normalizeConfig(initialConfig);
        let ctx = null;
        let compressor = null;
        let masterGain = null;
        let audioUnavailable = !AudioCtx;
        let volume = clampVolume(config.default_volume);
        let hasCustomVolume = false;
        let muted = readMutedPreference(config.storage_keys.muted);

        function normalizeConfig(raw) {
            const safe = raw && typeof raw === 'object' ? raw : {};

            return {
                enabled: safe.enabled !== false,
                default_volume: clampVolume(safe.default_volume ?? 0.7),
                min_interval_ms: Math.max(0, Number(safe.min_interval_ms ?? 45) || 0),
                storage_keys: {
                    muted: safe.storage_keys?.muted || 'pos_sound_muted',
                },
                sounds: safe.sounds && typeof safe.sounds === 'object' ? safe.sounds : {},
            };
        }

        function clampVolume(value) {
            const numeric = Number(value);
            if (!Number.isFinite(numeric)) {
                return 0.7;
            }

            return Math.min(1, Math.max(0, numeric));
        }

        function readMutedPreference(storageKey) {
            try {
                return window.localStorage.getItem(storageKey) === 'true';
            } catch (_) {
                return false;
            }
        }

        function writeMutedPreference(storageKey, isMuted) {
            try {
                window.localStorage.setItem(storageKey, isMuted ? 'true' : 'false');
            } catch (_) {
                // Ignore storage errors in restricted or private browsing contexts
            }
        }

        function syncMasterGain() {
            if (!masterGain || !ctx) {
                return;
            }

            try {
                masterGain.gain.setValueAtTime(muted ? 0 : volume, ctx.currentTime);
            } catch (_) {
                // Ignore audio parameter scheduling issues on closed contexts
            }
        }

        function ensureContext() {
            if (audioUnavailable || !AudioCtx) {
                return null;
            }

            if (!ctx || ctx.state === 'closed') {
                if (ctx && ctx.state === 'closed') {
                    bufferCache.clear();
                    pendingBufferLoads.clear();
                }

                try {
                    ctx = new AudioCtx();

                    compressor = ctx.createDynamicsCompressor();
                    compressor.threshold.setValueAtTime(-16, ctx.currentTime);
                    compressor.knee.setValueAtTime(18, ctx.currentTime);
                    compressor.ratio.setValueAtTime(6, ctx.currentTime);
                    compressor.attack.setValueAtTime(0.003, ctx.currentTime);
                    compressor.release.setValueAtTime(0.15, ctx.currentTime);

                    masterGain = ctx.createGain();
                    masterGain.gain.setValueAtTime(muted ? 0 : volume, ctx.currentTime);

                    compressor.connect(masterGain);
                    masterGain.connect(ctx.destination);
                } catch (_) {
                    audioUnavailable = true;
                    ctx = null;
                    compressor = null;
                    masterGain = null;

                    return null;
                }
            }

            return ctx;
        }

        function scheduleNote(audioCtx, note, profileGain, filterHz) {
            const delaySec = Math.max(0, Number(note?.delay_ms ?? 0) || 0) / 1000;
            const durationSec = Math.max(0.02, (Number(note?.duration_ms ?? 75) || 75) / 1000);
            const freqStart = Math.max(20, Number(note?.freq ?? 440) || 440);
            const freqEnd = note?.freq_end !== undefined && note?.freq_end !== null
                ? Math.max(20, Number(note.freq_end) || freqStart)
                : null;
            const gainTarget = Math.min(1, Math.max(0.001, Number(profileGain ?? 0.4) || 0.4));
            const wave = ['sine', 'triangle', 'sawtooth', 'square'].includes(note?.wave)
                ? note.wave
                : 'sine';

            const start = audioCtx.currentTime + delaySec;
            const end = start + durationSec;
            const attack = Math.min(0.005, durationSec * 0.25);

            const osc = audioCtx.createOscillator();
            const env = audioCtx.createGain();
            let filter = null;

            osc.type = wave;
            osc.frequency.setValueAtTime(freqStart, start);

            if (freqEnd !== null && freqEnd !== freqStart) {
                osc.frequency.exponentialRampToValueAtTime(freqEnd, end);
            }

            env.gain.setValueAtTime(0.0001, start);
            env.gain.linearRampToValueAtTime(gainTarget, start + attack);
            env.gain.exponentialRampToValueAtTime(0.0001, end);

            if (filterHz && Number(filterHz) > 0) {
                filter = audioCtx.createBiquadFilter();
                filter.type = 'lowpass';
                filter.frequency.setValueAtTime(Number(filterHz), start);
                osc.connect(filter);
                filter.connect(env);
            } else {
                osc.connect(env);
            }

            env.connect(compressor);

            osc.onended = () => {
                try {
                    osc.disconnect();
                    if (filter) {
                        filter.disconnect();
                    }
                    env.disconnect();
                } catch (_) {
                    // Ignore disconnect cleanup errors
                }
            };

            osc.start(start);
            osc.stop(end + 0.01);
        }

        function playSynthesized(audioCtx, profile) {
            const notes = Array.isArray(profile?.notes) ? profile.notes : [];
            if (notes.length === 0) {
                return;
            }

            const gain = profile.gain ?? 0.4;
            const filterHz = profile.filter_hz ?? null;

            notes.forEach((note) => {
                scheduleNote(audioCtx, note, gain, filterHz);
            });
        }

        function playAudioBuffer(audioCtx, buffer, gainAmount) {
            const source = audioCtx.createBufferSource();
            const gainNode = audioCtx.createGain();
            const gainTarget = Math.min(1, Math.max(0.001, Number(gainAmount ?? 0.7) || 0.7));

            source.buffer = buffer;
            gainNode.gain.setValueAtTime(gainTarget, audioCtx.currentTime);

            source.connect(gainNode);
            gainNode.connect(compressor);

            source.onended = () => {
                try {
                    source.disconnect();
                    gainNode.disconnect();
                } catch (_) {
                    // Ignore disconnect cleanup errors
                }
            };

            source.start(audioCtx.currentTime);
        }

        async function loadAndPlayFile(audioCtx, fileUrl, profile) {
            if (bufferCache.has(fileUrl)) {
                playAudioBuffer(audioCtx, bufferCache.get(fileUrl), profile.gain);
                return;
            }

            try {
                let loadPromise = pendingBufferLoads.get(fileUrl);
                if (!loadPromise) {
                    loadPromise = fetch(fileUrl)
                        .then((response) => {
                            if (!response.ok) {
                                throw new Error(`HTTP ${response.status}`);
                            }
                            return response.arrayBuffer();
                        })
                        .then((arrayBuffer) => audioCtx.decodeAudioData(arrayBuffer))
                        .then((decoded) => {
                            bufferCache.set(fileUrl, decoded);
                            return decoded;
                        })
                        .finally(() => {
                            pendingBufferLoads.delete(fileUrl);
                        });

                    pendingBufferLoads.set(fileUrl, loadPromise);
                }

                const decodedBuffer = await loadPromise;
                if (!muted && config.enabled) {
                    playAudioBuffer(audioCtx, decodedBuffer, profile.gain);
                }
            } catch (_) {
                // Automatic fallback to synthesized cue if audio file fails to fetch or decode
                if (!muted && config.enabled) {
                    playSynthesized(audioCtx, profile);
                }
            }
        }

        function executePlay(audioCtx, profile) {
            const fileUrl = typeof profile?.file === 'string' && profile.file.trim() !== ''
                ? profile.file.trim()
                : null;

            if (fileUrl) {
                loadAndPlayFile(audioCtx, fileUrl, profile);
                return;
            }

            playSynthesized(audioCtx, profile);
        }

        function unlockOnFirstGesture() {
            if (!config.enabled || muted) {
                return;
            }

            const audioCtx = ensureContext();
            if (!audioCtx) {
                return;
            }

            if (audioCtx.state === 'suspended') {
                audioCtx.resume().catch(() => {});
            }
        }

        document.addEventListener('pointerdown', unlockOnFirstGesture, { once: true, passive: true });
        document.addEventListener('keydown', unlockOnFirstGesture, { once: true, passive: true });

        const engine = {
            configure(newConfig) {
                const previousStorageKey = config.storage_keys.muted;
                config = normalizeConfig(newConfig);

                if (config.storage_keys.muted !== previousStorageKey) {
                    muted = readMutedPreference(config.storage_keys.muted);
                }

                if (!hasCustomVolume) {
                    volume = clampVolume(config.default_volume);
                }
                syncMasterGain();
            },

            play(type) {
                if (!config.enabled || muted || !type) {
                    return;
                }

                const profile = config.sounds?.[type];
                if (!profile) {
                    return;
                }

                const now = performance.now();
                const last = lastPlayedAt.get(type);
                if (config.min_interval_ms > 0 && last !== undefined && (now - last) < config.min_interval_ms) {
                    return;
                }
                lastPlayedAt.set(type, now);

                const audioCtx = ensureContext();
                if (!audioCtx) {
                    return;
                }

                if (audioCtx.state === 'suspended') {
                    audioCtx.resume()
                        .then(() => {
                            if (!muted && config.enabled) {
                                executePlay(audioCtx, profile);
                            }
                        })
                        .catch(() => {});
                    return;
                }

                executePlay(audioCtx, profile);
            },

            isMuted() {
                return muted;
            },

            setMuted(value) {
                muted = Boolean(value);
                writeMutedPreference(config.storage_keys.muted, muted);
                syncMasterGain();
                window.dispatchEvent(new CustomEvent('pos-sound-state-changed', {
                    detail: { muted },
                }));

                return muted;
            },

            toggleMute() {
                return this.setMuted(!muted);
            },

            setVolume(newVolume) {
                hasCustomVolume = true;
                volume = clampVolume(newVolume);
                syncMasterGain();

                return volume;
            },

            getVolume() {
                return volume;
            },
        };

        window.PosSoundEngine = engine;

        window.addEventListener('play-sound', (event) => {
            const detail = event?.detail;
            const type = detail?.type ?? detail?.[0]?.type ?? (typeof detail === 'string' ? detail : null);
            engine.play(type);
        });
    })();
</script>
