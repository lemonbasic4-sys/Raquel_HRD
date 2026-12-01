(function () {
    'use strict';

    const style = document.createElement('style');
    style.textContent = `
        .photo-crop-overlay{position:fixed;inset:0;z-index:3000;display:flex;align-items:center;justify-content:center;padding:16px;background:rgba(0,0,0,.78)}
        .photo-crop-overlay[hidden]{display:none}
        .photo-crop-panel{width:min(100%,420px);max-height:calc(100vh - 32px);overflow:auto;padding:20px;border-radius:16px;background:#fff;box-shadow:0 20px 60px #0006;color:#1c2b1d}
        .photo-crop-panel h2{margin:0 0 6px;font-size:1.1rem}
        .photo-crop-panel p{margin:0 0 14px;font-size:.85rem;color:#647067}
        .photo-crop-canvas{display:block;width:min(100%,320px);height:auto;aspect-ratio:1;margin:auto;border-radius:10px;touch-action:none;cursor:grab;background:#edf0ea}
        .photo-crop-panel label{display:block;margin:14px 0 4px;font-size:.85rem;font-weight:700}
        .photo-crop-panel input[type=range]{width:100%}
        .photo-crop-actions{display:flex;justify-content:flex-end;gap:8px;margin-top:16px}
        .photo-crop-actions button{min-height:42px;padding:8px 16px;border-radius:8px;border:1px solid #bdc9bb;background:#fff;font-weight:700}
        .photo-crop-actions .photo-crop-save{border-color:#163b0d;background:#163b0d;color:#fff}
    `;
    document.head.appendChild(style);

    const overlay = document.createElement('div');
    overlay.className = 'photo-crop-overlay';
    overlay.hidden = true;
    overlay.setAttribute('role', 'dialog');
    overlay.setAttribute('aria-modal', 'true');
    overlay.setAttribute('aria-label', 'Crop profile picture');
    overlay.innerHTML = '<div class="photo-crop-panel"><h2>Adjust profile picture</h2><p>Drag to position the photo inside the square.</p><canvas class="photo-crop-canvas" width="320" height="320"></canvas><label for="photoCropZoom">Zoom</label><input id="photoCropZoom" type="range" min="1" max="3" step="0.01" value="1"><div class="photo-crop-actions"><button type="button" class="photo-crop-cancel">Cancel</button><button type="button" class="photo-crop-save">Use Photo</button></div></div>';
    document.body.appendChild(overlay);

    const canvas = overlay.querySelector('canvas');
    const context = canvas.getContext('2d');
    const zoomControl = overlay.querySelector('#photoCropZoom');
    const saveButton = overlay.querySelector('.photo-crop-save');
    let active = null;
    let dragging = null;

    function draw() {
        if (!active) return;
        const size = canvas.width;
        const image = active.image;
        const baseScale = Math.max(size / image.naturalWidth, size / image.naturalHeight);
        const scale = baseScale * Number(zoomControl.value);
        const width = image.naturalWidth * scale;
        const height = image.naturalHeight * scale;
        active.x = Math.max(size - width, Math.min(0, active.x));
        active.y = Math.max(size - height, Math.min(0, active.y));
        context.clearRect(0, 0, size, size);
        context.drawImage(image, active.x, active.y, width, height);
    }

    function close(save) {
        if (!active) return;
        const previous = active;
        active = null;
        overlay.hidden = true;
        document.body.style.overflow = previous.bodyOverflow;
        URL.revokeObjectURL(previous.url);
        if (!save) {
            previous.input.value = '';
            if (previous.preview) previous.preview.src = previous.previewSrc;
            if (previous.previewContainer) previous.previewContainer.style.display = previous.previewDisplay;
        }
    }

    document.addEventListener('change', function (event) {
        const input = event.target;
        if (!(input instanceof HTMLInputElement) || input.type !== 'file' ||
            !['profile_picture', 'profile_photo'].includes(input.name) || !input.files[0]) return;
        const file = input.files[0];
        if (!/^image\/(jpeg|png|webp|gif)$/.test(file.type)) return;
        const preview = document.getElementById(input.name === 'profile_photo' ? 'photoPreview' : 'profilePreview');
        const previewContainer = document.getElementById('profilePreviewContainer');
        const url = URL.createObjectURL(file);
        const image = new Image();
        const originalSrc = preview ? preview.src : '';
        const originalDisplay = previewContainer ? previewContainer.style.display : '';
        image.onload = function () {
            const size = canvas.width;
            const scale = Math.max(size / image.naturalWidth, size / image.naturalHeight);
            active = {
                input, image, url, preview, previewContainer,
                previewSrc: originalSrc, previewDisplay: originalDisplay,
                bodyOverflow: document.body.style.overflow,
                x: (size - image.naturalWidth * scale) / 2,
                y: (size - image.naturalHeight * scale) / 2
            };
            zoomControl.value = '1';
            overlay.hidden = false;
            document.body.style.overflow = 'hidden';
            draw();
            saveButton.focus();
        };
        image.onerror = function () { URL.revokeObjectURL(url); input.value = ''; };
        image.src = url;
    }, true);

    zoomControl.addEventListener('input', function () {
        if (!active) return;
        const previousScale = active.zoom || 1;
        const nextScale = Number(zoomControl.value);
        active.x = canvas.width / 2 - (canvas.width / 2 - active.x) * nextScale / previousScale;
        active.y = canvas.height / 2 - (canvas.height / 2 - active.y) * nextScale / previousScale;
        active.zoom = nextScale;
        draw();
    });
    canvas.addEventListener('pointerdown', function (event) {
        if (!active) return;
        dragging = { x: event.clientX, y: event.clientY };
        canvas.setPointerCapture(event.pointerId);
    });
    canvas.addEventListener('pointermove', function (event) {
        if (!active || !dragging) return;
        const ratio = canvas.width / canvas.getBoundingClientRect().width;
        active.x += (event.clientX - dragging.x) * ratio;
        active.y += (event.clientY - dragging.y) * ratio;
        dragging = { x: event.clientX, y: event.clientY };
        draw();
    });
    canvas.addEventListener('pointerup', function () { dragging = null; });
    canvas.addEventListener('pointercancel', function () { dragging = null; });
    overlay.querySelector('.photo-crop-cancel').addEventListener('click', function () { close(false); });
    document.addEventListener('keydown', function (event) {
        if (event.key === 'Escape' && active) { event.stopPropagation(); close(false); }
    }, true);
    saveButton.addEventListener('click', function () {
        if (!active) return;
        const current = active;
        const output = document.createElement('canvas');
        output.width = output.height = 512;
        const outputContext = output.getContext('2d');
        outputContext.fillStyle = '#fff';
        outputContext.fillRect(0, 0, 512, 512);
        outputContext.drawImage(canvas, 0, 0, 512, 512);
        output.toBlob(function (blob) {
            if (!blob) return;
            const transfer = new DataTransfer();
            transfer.items.add(new File([blob], 'profile-photo.jpg', { type: 'image/jpeg' }));
            current.input.files = transfer.files;
            const previewUrl = URL.createObjectURL(blob);
            if (current.preview) current.preview.src = previewUrl;
            if (current.previewContainer) current.previewContainer.style.display = 'block';
            close(true);
        }, 'image/jpeg', 0.88);
    });
})();
