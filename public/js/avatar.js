(() => {
  const controls = document.querySelector('[data-avatar]');
  if (!controls) return;

  const dialog = controls.querySelector('dialog');
  const form = dialog.querySelector('form');
  const file = form.querySelector('input[type="file"]');
  const zoom = form.querySelector('input[type="range"]');
  const crop = form.querySelector('.avatar-crop');
  const canvas = crop.querySelector('canvas');
  const context = canvas.getContext('2d');
  if (!context || !dialog.showModal) return;

  const save = form.querySelector('[data-avatar-save]');
  const cancel = form.querySelector('[data-avatar-cancel]');
  const remove = controls.querySelector('[data-avatar-delete]');
  const error = form.querySelector('[data-avatar-error]');
  const saving = form.querySelector('[data-avatar-saving]');
  const feedback = document.querySelector('[data-avatar-feedback]');
  const headers = { 'X-Avatar-Csrf': controls.dataset.csrf };

  const cropSize = 284;
  const inset = (canvas.width - cropSize) / 2;
  const maxFileSize = 20 * 1024 * 1024;
  const rasterTypes = ['image/jpeg', 'image/png', 'image/webp', 'image/avif', 'image/gif'];
  let image = null;
  let offsetX = 0;
  let offsetY = 0;
  let selection = 0;
  let drag = null;
  let busy = false;

  function draw() {
    const fitScale = cropSize / Math.max(image.naturalWidth, image.naturalHeight);
    const fillScale = cropSize / Math.min(image.naturalWidth, image.naturalHeight);
    const scale = fitScale * (4 * fillScale / fitScale) ** zoom.valueAsNumber;
    const width = image.naturalWidth * scale;
    const height = image.naturalHeight * scale;
    const maxX = Math.max(0, (width - cropSize) / 2);
    const maxY = Math.max(0, (height - cropSize) / 2);
    offsetX = Math.max(-maxX, Math.min(maxX, offsetX));
    offsetY = Math.max(-maxY, Math.min(maxY, offsetY));

    const left = (canvas.width - width) / 2 + offsetX;
    const top = (canvas.height - height) / 2 + offsetY;
    context.fillStyle = '#fff';
    context.fillRect(0, 0, canvas.width, canvas.height);
    context.drawImage(image, left, top, width, height);
    context.fillStyle = 'rgba(21, 27, 35, .64)';
    context.beginPath();
    context.rect(0, 0, canvas.width, canvas.height);
    context.rect(inset, inset, cropSize, cropSize);
    context.fill('evenodd');
    context.strokeStyle = '#fff';
    context.lineWidth = 2;
    context.strokeRect(inset - 1, inset - 1, cropSize + 2, cropSize + 2);

    return { left, top, width, height };
  }

  function resetCrop() {
    image = null;
    drag = null;
    offsetX = 0;
    offsetY = 0;
    zoom.value = zoom.min;
    crop.hidden = true;
    save.disabled = true;
    error.hidden = true;
  }

  function showStatus(element, message) {
    element.hidden = false;
    element.textContent = message;
  }

  async function requestChange(path, body) {
    let response;
    try {
      response = await fetch(path, { method: 'POST', headers, body });
    } catch {
      throw new Error('network');
    }
    if (response.status === 204) return;

    const payload = await response.json().catch(() => null);
    const statusErrors = { 401: 'session-expired', 403: 'stale-page', 413: 'too-large', 422: 'invalid-image' };
    throw new Error(payload?.error || statusErrors[response.status] || 'server');
  }

  function changeError(failure, fallback) {
    return controls.getAttribute('data-error-' + failure?.message) ?? controls.getAttribute('data-error-' + fallback);
  }

  function reloadWithStatus(status) {
    const url = new URL(window.location.href);
    url.searchParams.set('updated', status);
    window.location.replace(url);
  }

  controls.querySelectorAll('[data-avatar-open]').forEach((button) => {
    button.disabled = false;
    button.hidden = false;
    button.addEventListener('click', () => {
      if (!busy) dialog.showModal();
    });
  });

  cancel.addEventListener('click', () => dialog.close());
  dialog.addEventListener('cancel', (event) => {
    if (busy) event.preventDefault();
  });
  dialog.addEventListener('close', () => {
    selection += 1;
    form.reset();
    resetCrop();
  });

  file.addEventListener('change', async () => {
    const current = ++selection;
    resetCrop();
    const picked = file.files[0];
    if (!picked) return;

    if (!rasterTypes.includes(picked.type) || picked.size > maxFileSize) {
      showStatus(error, controls.dataset.invalid);
      return;
    }

    const candidate = new Image();
    const url = URL.createObjectURL(picked);
    try {
      candidate.src = url;
      await candidate.decode();
      if (current !== selection || !dialog.open) return;
      image = candidate;
      draw();
      crop.hidden = false;
      save.disabled = false;
    } catch {
      if (current === selection && dialog.open) showStatus(error, controls.dataset.invalid);
    } finally {
      URL.revokeObjectURL(url);
    }
  });

  zoom.addEventListener('input', () => draw());
  canvas.addEventListener('pointerdown', (event) => {
    if (busy || !image || drag || event.button !== 0) return;
    canvas.setPointerCapture(event.pointerId);
    drag = { id: event.pointerId, x: event.clientX, y: event.clientY };
  });
  canvas.addEventListener('pointermove', (event) => {
    if (busy || event.pointerId !== drag?.id) return;
    const ratio = canvas.width / canvas.getBoundingClientRect().width;
    offsetX += (event.clientX - drag.x) * ratio;
    offsetY += (event.clientY - drag.y) * ratio;
    drag.x = event.clientX;
    drag.y = event.clientY;
    draw();
  });
  canvas.addEventListener('lostpointercapture', () => { drag = null; });
  canvas.addEventListener('keydown', (event) => {
    if (busy || !image) return;
    const movement = {
      ArrowLeft: [-5, 0], ArrowRight: [5, 0], ArrowUp: [0, -5], ArrowDown: [0, 5],
    }[event.key];
    if (!Array.isArray(movement)) return;
    event.preventDefault();
    offsetX += movement[0];
    offsetY += movement[1];
    draw();
  });

  form.addEventListener('submit', async (event) => {
    event.preventDefault();
    if (!image || busy) return;

    busy = true;
    for (const control of [file, zoom, save, cancel]) control.disabled = true;
    saving.hidden = false;
    error.hidden = true;
    try {
      const { left, top, width, height } = draw();
      const output = document.createElement('canvas');
      output.width = output.height = 512;
      const target = output.getContext('2d', { alpha: false });
      const ratio = output.width / cropSize;
      target.fillStyle = '#fff';
      target.fillRect(0, 0, output.width, output.height);
      target.drawImage(image, (left - inset) * ratio, (top - inset) * ratio, width * ratio, height * ratio);
      const jpeg = await new Promise((resolve) => output.toBlob(resolve, 'image/jpeg', 0.92));
      if (!jpeg) throw new Error('encode');

      const body = new FormData();
      body.append('avatar', jpeg, 'avatar.jpg');
      await requestChange('/account/avatar', body);
      reloadWithStatus('avatar');
    } catch (failure) {
      busy = false;
      saving.hidden = true;
      for (const control of [file, zoom, save, cancel]) control.disabled = false;
      showStatus(error, changeError(failure, 'encode'));
    }
  });

  if (!remove) return;
  remove.hidden = false;
  remove.addEventListener('click', async () => {
    if (busy || !window.confirm(controls.dataset.deleteConfirm)) return;
    busy = true;
    remove.disabled = true;
    feedback.classList.remove('error');
    showStatus(feedback, controls.dataset.deleting);
    try {
      await requestChange('/account/avatar/delete');
      reloadWithStatus('avatar-deleted');
    } catch (failure) {
      busy = false;
      remove.disabled = false;
      feedback.classList.add('error');
      showStatus(feedback, changeError(failure, 'server'));
    }
  });
})();
