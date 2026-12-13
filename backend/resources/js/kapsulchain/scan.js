export function initScanPage() {
    const root = document.querySelector('[data-page="scan"]');
    if (!root) return;

    const video = document.getElementById('qr-video');
    const placeholder = document.getElementById('qr-placeholder');
    const startBtn = document.getElementById('start-camera-btn');
    const stopBtn = document.getElementById('stop-camera-btn');
    const statusEl = document.getElementById('camera-status');
    const jsonInput = document.getElementById('qr-json-input');
    const parseBtn = document.getElementById('parse-json-btn');
    const machineIdInput = document.getElementById('scan-machine-id');
    const nonceInput = document.getElementById('scan-machine-nonce');
    const configVersionInput = document.getElementById('scan-config-version');
    const errorBox = document.getElementById('scan-error');
    const form = document.getElementById('manual-scan-form');

    let stream = null;
    let timer = null;

    function showError(msg) {
        if (!errorBox) return;
        errorBox.textContent = msg;
        errorBox.classList.remove('hidden');
    }

    function clearError() {
        errorBox?.classList.add('hidden');
    }

    function applyQrPayload(rawText) {
        try {
            const parsed = JSON.parse(rawText);
            if (!parsed.machine_id || !parsed.nonce) {
                showError('JSON QR tidak memiliki field machine_id atau nonce.');
                return false;
            }
            if (machineIdInput) machineIdInput.value = String(parsed.machine_id).toUpperCase();
            if (nonceInput) nonceInput.value = String(parsed.nonce).trim();
            if (parsed.config_version && configVersionInput) {
                configVersionInput.value = String(parsed.config_version);
            }
            clearError();
            return true;
        } catch {
            showError('Format JSON QR payload tidak valid.');
            return false;
        }
    }

    function stopCamera() {
        if (timer) {
            clearInterval(timer);
            timer = null;
        }
        if (stream) {
            stream.getTracks().forEach((t) => t.stop());
            stream = null;
        }
        video?.classList.add('hidden');
        placeholder?.classList.remove('hidden');
        startBtn?.classList.remove('hidden');
        stopBtn?.classList.add('hidden');
    }

    startBtn?.addEventListener('click', async () => {
        if (!navigator.mediaDevices?.getUserMedia) {
            if (statusEl) statusEl.textContent = 'Kamera tidak tersedia di browser ini. Gunakan input manual di bawah.';
            return;
        }
        try {
            stream = await navigator.mediaDevices.getUserMedia({ video: { facingMode: 'environment' } });
            if (video) {
                video.srcObject = stream;
                await video.play();
                video.classList.remove('hidden');
            }
            placeholder?.classList.add('hidden');
            startBtn.classList.add('hidden');
            stopBtn?.classList.remove('hidden');

            if ('BarcodeDetector' in window) {
                const detector = new window.BarcodeDetector({ formats: ['qr_code'] });
                if (statusEl) statusEl.textContent = 'Memindai QR dari layar mesin...';
                timer = setInterval(async () => {
                    if (!video || video.readyState < 2) return;
                    try {
                        const codes = await detector.detect(video);
                        if (codes.length > 0 && codes[0].rawValue) {
                            const raw = codes[0].rawValue;
                            if (jsonInput) jsonInput.value = raw;
                            if (applyQrPayload(raw)) {
                                stopCamera();
                                if (statusEl) statusEl.textContent = 'QR terdeteksi! Periksa data di bawah lalu lanjutkan.';
                            }
                        }
                    } catch {
                        // ignore single frame error
                    }
                }, 400);
            } else if (statusEl) {
                statusEl.textContent = 'Browser ini tidak mendukung BarcodeDetector QR otomatis. Gunakan input manual JSON/nonce di bawah.';
            }
        } catch {
            if (statusEl) statusEl.textContent = 'Izin kamera ditolak atau tidak tersedia. Gunakan input manual di bawah.';
        }
    });

    stopBtn?.addEventListener('click', stopCamera);

    parseBtn?.addEventListener('click', () => {
        const raw = jsonInput?.value?.trim() || '';
        if (!raw) {
            showError('Tempel JSON QR payload terlebih dahulu.');
            return;
        }
        applyQrPayload(raw);
    });

    root.querySelectorAll('[data-pick-machine]').forEach((btn) => {
        btn.addEventListener('click', () => {
            if (machineIdInput) machineIdInput.value = btn.getAttribute('data-pick-machine') || '';
        });
    });

    form?.addEventListener('submit', (event) => {
        clearError();
        if (!machineIdInput?.value?.trim()) {
            event.preventDefault();
            showError('Machine ID wajib diisi.');
            return;
        }
        if (!nonceInput?.value?.trim()) {
            event.preventDefault();
            showError('Machine nonce sekali pakai dari sesi perangkat wajib diisi.');
        }
    });

    window.addEventListener('beforeunload', stopCamera);
}
