/* Profile photo: zoom and drag-to-move before saving (views/partials/self-profile.php, profile_photo_upload_form).
   The preview shows the photo with the circle people will see. On save the framed square (512 × 512 JPEG)
   replaces the chosen file, so the server stores exactly what was framed. Without a new file, the current
   photo can be re-framed. */
(function () {
  const OUT = 512;

  function setup(box) {
    if (box.dataset.ready) return;
    box.dataset.ready = '1';
    const form = box.closest('form');
    const input = form && form.querySelector('input[name="profileImage"]');
    const canvas = box.querySelector('canvas');
    const slider = box.querySelector('input[type="range"]');
    if (!input || !canvas || !slider) return;
    const ctx = canvas.getContext('2d');
    const S = canvas.width;
    let img = null, w = 0, h = 0, min = 1, max = 1, cover = 1, scale = 1, x = 0, y = 0, fromCurrent = false;

    // The slider runs on a log scale from "whole photo fits" to 4 × "fills the circle".
    const toSlider = (s) => Math.round(100 * Math.log(s / min) / Math.log(max / min || 2));
    const fromSlider = (v) => min * Math.pow(max / min || 2, v / 100);

    function clamp() {
      const limit = (size) => Math.abs(size * scale - S) / 2;
      x = Math.max(-limit(w), Math.min(limit(w), x));
      y = Math.max(-limit(h), Math.min(limit(h), y));
    }

    function draw(target, size) {
      const c = target.getContext('2d');
      const k = size / S;
      c.fillStyle = '#ffffff';
      c.fillRect(0, 0, size, size);
      const dw = w * scale * k, dh = h * scale * k;
      c.imageSmoothingQuality = 'high';
      c.drawImage(img, (size - dw) / 2 + x * k, (size - dh) / 2 + y * k, dw, dh);
    }

    function render() {
      if (!img) return;
      draw(canvas, S);
      // Dim what falls outside the circle.
      ctx.save();
      ctx.fillStyle = 'rgba(15, 23, 42, .55)';
      ctx.beginPath();
      ctx.rect(0, 0, S, S);
      ctx.arc(S / 2, S / 2, S / 2 - 2, 0, Math.PI * 2, true);
      ctx.fill('evenodd');
      ctx.strokeStyle = 'rgba(255, 255, 255, .9)';
      ctx.lineWidth = 3;
      ctx.beginPath();
      ctx.arc(S / 2, S / 2, S / 2 - 2, 0, Math.PI * 2);
      ctx.stroke();
      ctx.restore();
    }

    function zoomTo(next) {
      scale = Math.max(min, Math.min(max, next));
      slider.value = String(toSlider(scale));
      clamp();
      render();
    }

    function reset() {
      scale = cover; x = 0; y = 0;
      slider.value = String(toSlider(scale));
      render();
    }

    function load(src, current) {
      const next = new Image();
      next.onload = () => {
        img = next; w = next.naturalWidth; h = next.naturalHeight;
        min = S / Math.max(w, h); cover = S / Math.min(w, h); max = cover * 4;
        fromCurrent = current;
        box.hidden = false;
        input.required = !current;
        reset();
      };
      next.onerror = () => { if (!current) { img = null; box.hidden = true; } };
      next.src = src;
    }

    if (box.dataset.current) load(box.dataset.current, true);

    input.addEventListener('change', () => {
      const file = input.files && input.files[0];
      if (file && /^image\/(jpeg|png|webp)$/.test(file.type)) load(URL.createObjectURL(file), false);
    });
    slider.addEventListener('input', () => zoomTo(fromSlider(Number(slider.value))));
    box.querySelector('[data-crop-reset]').addEventListener('click', reset);

    // Drag (mouse, touch or pen). Positions are in canvas pixels, so scale by its on-screen size.
    let drag = null;
    canvas.addEventListener('pointerdown', (event) => {
      if (!img) return;
      drag = { px: event.clientX, py: event.clientY, x, y, k: S / canvas.getBoundingClientRect().width };
      canvas.setPointerCapture(event.pointerId);
      canvas.classList.add('dragging');
    });
    canvas.addEventListener('pointermove', (event) => {
      if (!drag) return;
      x = drag.x + (event.clientX - drag.px) * drag.k;
      y = drag.y + (event.clientY - drag.py) * drag.k;
      clamp();
      render();
    });
    const stop = () => { drag = null; canvas.classList.remove('dragging'); };
    canvas.addEventListener('pointerup', stop);
    canvas.addEventListener('pointercancel', stop);
    canvas.addEventListener('wheel', (event) => {
      if (!img) return;
      event.preventDefault();
      zoomTo(scale * (event.deltaY < 0 ? 1.08 : 1 / 1.08));
    }, { passive: false });
    canvas.addEventListener('keydown', (event) => {
      const moves = { ArrowLeft: [-10, 0], ArrowRight: [10, 0], ArrowUp: [0, -10], ArrowDown: [0, 10] };
      if (moves[event.key]) { x += moves[event.key][0]; y += moves[event.key][1]; clamp(); render(); }
      else if (event.key === '+' || event.key === '=') zoomTo(scale * 1.08);
      else if (event.key === '-') zoomTo(scale / 1.08);
      else return;
      event.preventDefault();
    });

    // Runs in the capture phase, before the dialog's own submit handler posts the form.
    form.cropPhoto = () => {
      if (!img) return;
      const out = document.createElement('canvas');
      out.width = OUT; out.height = OUT;
      draw(out, OUT);
      const data = atob(out.toDataURL('image/jpeg', 0.9).split(',')[1]);
      const bytes = new Uint8Array(data.length);
      for (let i = 0; i < data.length; i++) bytes[i] = data.charCodeAt(i);
      try {
        const files = new DataTransfer();
        files.items.add(new File([bytes], 'profile-photo.jpg', { type: 'image/jpeg' }));
        input.files = files.files;
      } catch (e) {
        if (fromCurrent) input.required = true; // can't attach: ask for a file instead of saving nothing
      }
    };
  }

  document.addEventListener('submit', (event) => {
    if (typeof event.target.cropPhoto === 'function') event.target.cropPhoto();
  }, true);

  // The pop-up is a copy of the hidden form, made when it opens: set up each copy as it appears.
  const scan = () => document.querySelectorAll('[data-photo-crop]:not([data-ready])').forEach((box) => {
    if (!box.closest('details')) setup(box);
  });
  new MutationObserver(scan).observe(document.body, { childList: true, subtree: true });
  scan();
})();
