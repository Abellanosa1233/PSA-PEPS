/* The phone's document scanner (views/pages/coe-scan.php), for a signed COE or Special Order. Each photo's paper is found
   and cut out, straightened to a flat page and cleaned (shadows gone, white paper, dark ink). Pages can be added, turned,
   cropped by hand or taken again; then they are sent as JPGs and the server makes one PDF (api/lib/coe-scan.php).
   Everything happens on the phone, without a library or another website. The photo functions are on window.DocumentScanner. */
(() => {
  const MAX_SOURCE = 3000; // longest side a photo is read at
  const PAGE_WIDTH = 1654; // a page's short side: 200 dots an inch on A4

  /* ---------- Photo functions ---------- */

  function canvasOf(width, height) {
    const canvas = document.createElement('canvas');
    canvas.width = Math.max(1, Math.round(width));
    canvas.height = Math.max(1, Math.round(height));
    return canvas;
  }

  /* The photo upright (browsers apply the camera's rotation when drawing) and no larger than needed. */
  async function loadPhoto(blob) {
    const url = URL.createObjectURL(blob);
    try {
      const image = new Image();
      image.src = url;
      await image.decode();
      const scale = Math.min(1, MAX_SOURCE / Math.max(image.naturalWidth, image.naturalHeight));
      const canvas = canvasOf(image.naturalWidth * scale, image.naturalHeight * scale);
      canvas.getContext('2d', { willReadFrequently: true }).drawImage(image, 0, 0, canvas.width, canvas.height);
      return canvas;
    } finally {
      URL.revokeObjectURL(url);
    }
  }

  /* Each pixel becomes the largest (or smallest) of its neighbours within r, one direction at a time. */
  function spread(source, w, h, r, largest) {
    const pick = largest ? Math.max : Math.min;
    let from = source;
    for (const [step, count, lineStep, lines] of [[1, w, w, h], [w, h, 1, w]]) {
      const to = new Float32Array(from.length);
      for (let line = 0; line < lines; line++) {
        for (let i = 0; i < count; i++) {
          let value = from[line * lineStep + i * step];
          for (let k = Math.max(0, i - r); k <= Math.min(count - 1, i + r); k++) value = pick(value, from[line * lineStep + k * step]);
          to[line * lineStep + i * step] = value;
        }
      }
      from = to;
    }
    return from;
  }

  function blur(source, w, h) {
    const out = new Float32Array(source.length);
    for (let y = 0; y < h; y++) {
      for (let x = 0; x < w; x++) {
        let sum = 0;
        let n = 0;
        for (let j = Math.max(0, y - 1); j <= Math.min(h - 1, y + 1); j++) {
          for (let i = Math.max(0, x - 1); i <= Math.min(w - 1, x + 1); i++) { sum += source[j * w + i]; n++; }
        }
        out[y * w + x] = sum / n;
      }
    }
    return out;
  }

  /* Where lines a and b ([cos, sin, distance]) cross. */
  function crossing(a, b) {
    const d = a[0] * b[1] - a[1] * b[0];
    if (Math.abs(d) < 1e-6) return null;
    return [(a[2] * b[1] - a[1] * b[2]) / d, (a[0] * b[2] - a[2] * b[0]) / d];
  }

  function areaOf(c) {
    let sum = 0;
    for (let i = 0; i < 4; i++) sum += c[i][0] * c[(i + 1) % 4][1] - c[(i + 1) % 4][0] * c[i][1];
    return sum / 2;
  }

  /* The paper's corners in a photo, as [top left, top right, bottom right, bottom left], or null when it isn't clear.
     Text is wiped out of a small gray copy, straight edges are found (Hough), and the four that best enclose something
     large and brighter than what is around it win. */
  function detectCorners(photo) {
    const scale = 320 / Math.max(photo.width, photo.height);
    const small = canvasOf(photo.width * scale, photo.height * scale);
    const w = small.width;
    const h = small.height;
    const half = canvasOf(w * 3, h * 3); // in two steps, so thin things don't flicker into edges
    const halfContext = half.getContext('2d');
    halfContext.imageSmoothingQuality = 'high';
    halfContext.drawImage(photo, 0, 0, half.width, half.height);
    const context = small.getContext('2d', { willReadFrequently: true });
    context.imageSmoothingQuality = 'high';
    context.drawImage(half, 0, 0, w, h);
    const rgba = context.getImageData(0, 0, w, h).data;
    let gray = new Float32Array(w * h);
    for (let i = 0; i < gray.length; i++) gray[i] = rgba[i * 4] * 0.3 + rgba[i * 4 + 1] * 0.59 + rgba[i * 4 + 2] * 0.11;
    gray = blur(blur(spread(spread(gray, w, h, 4, true), w, h, 4, false), w, h), w, h);

    // Votes for lines x·cos + y·sin = distance, one degree apart, each from edge pixels facing that way.
    const reach = Math.ceil(Math.hypot(w, h));
    const width = reach * 2 + 1;
    const votes = new Float32Array(180 * width);
    const cos = Array.from({ length: 180 }, (_, t) => Math.cos(t * Math.PI / 180));
    const sin = Array.from({ length: 180 }, (_, t) => Math.sin(t * Math.PI / 180));
    for (let y = 2; y < h - 2; y++) {
      for (let x = 2; x < w - 2; x++) {
        const i = y * w + x;
        const gx = gray[i + 1] - gray[i - 1];
        const gy = gray[i + w] - gray[i - w];
        const strength = Math.hypot(gx, gy);
        if (strength < 2.5) continue;
        const facing = Math.round(Math.atan2(gy, gx) * 180 / Math.PI);
        for (let k = -5; k <= 5; k++) {
          const t = ((facing + k) % 180 + 180) % 180;
          votes[t * width + Math.round(x * cos[t] + y * sin[t]) + reach] += Math.min(strength, 20);
        }
      }
    }
    const strongest = (upright) => {
      const lines = [];
      const taken = [];
      const angles = Array.from({ length: 180 }, (_, t) => t).filter((t) => (upright ? t <= 40 || t >= 140 : t >= 50 && t <= 130));
      while (lines.length < 14) {
        let best = 0;
        let at = null;
        for (const t of angles) {
          for (let r = 0; r < width; r++) {
            const v = votes[t * width + r];
            if (v <= best) continue;
            if (taken.some(([tt, rr]) => {
              const turned = Math.abs(t - tt) > 90; // 179° and 0° are the same direction, with the distance's sign changed
              return Math.min(Math.abs(t - tt), 180 - Math.abs(t - tt)) <= 5 && Math.abs((turned ? 2 * reach - r : r) - rr) <= 7;
            })) continue;
            best = v;
            at = [t, r];
          }
        }
        if (!at || best < 120) break;
        taken.push(at);
        lines.push([cos[at[0]], sin[at[0]], at[1] - reach]);
      }
      // The photo's own borders, for a page that runs out of the picture.
      return lines.concat(upright ? [[1, 0, 0], [1, 0, w - 1]] : [[0, 1, 0], [0, 1, h - 1]]);
    };
    const across = (line, upright) => (upright ? (line[2] - line[1] * h / 2) / line[0] : (line[2] - line[0] * w / 2) / line[1]);
    const pairs = (lines, upright, least) => {
      const sorted = lines.map((line) => [across(line, upright), line]).sort((a, b) => a[0] - b[0]);
      const out = [];
      for (let i = 0; i < sorted.length; i++) {
        for (let j = i + 1; j < sorted.length; j++) if (sorted[j][0] - sorted[i][0] > least) out.push([sorted[i][1], sorted[j][1]]);
      }
      return out;
    };
    const at = (x, y) => {
      const i = Math.round(x);
      const j = Math.round(y);
      return i < 0 || j < 0 || i >= w || j >= h ? -1 : gray[j * w + i];
    };
    // How much of a side has paper on the inside and something darker outside, 0 to 1.
    const support = (a, b) => {
      const length = Math.hypot(b[0] - a[0], b[1] - a[1]);
      const nx = (b[1] - a[1]) / length; // outward, going clockwise
      const ny = -(b[0] - a[0]) / length;
      let sum = 0;
      for (let k = 1; k < 24; k++) {
        const x = a[0] + (b[0] - a[0]) * k / 24;
        const y = a[1] + (b[1] - a[1]) * k / 24;
        const outside = at(x + nx * 3, y + ny * 3);
        const inside = at(x - nx * 3, y - ny * 3);
        if (inside < 0) continue;
        sum += outside < 0 ? 0.3 : Math.max(0, Math.min(1, (inside - outside) / 18));
      }
      return sum / 23;
    };
    let best = 0;
    let found = null;
    const uprights = pairs(strongest(true), true, w * 0.25);
    for (const [top, bottom] of pairs(strongest(false), false, h * 0.25)) {
      for (const [left, right] of uprights) {
        const c = [crossing(top, left), crossing(top, right), crossing(bottom, right), crossing(bottom, left)];
        if (c.some((p) => !p || p[0] < -w * 0.03 || p[1] < -h * 0.03 || p[0] > w * 1.03 || p[1] > h * 1.03)) continue;
        const share = areaOf(c) / (w * h);
        if (share < 0.15) continue;
        const sides = c.map((p, i) => Math.hypot(c[(i + 1) % 4][0] - p[0], c[(i + 1) % 4][1] - p[1]));
        if (Math.min(sides[0], sides[2]) < Math.max(sides[0], sides[2]) * 0.5 || Math.min(sides[1], sides[3]) < Math.max(sides[1], sides[3]) * 0.5) continue;
        const s = c.map((p, i) => support(p, c[(i + 1) % 4]));
        const score = ((s[0] + s[1] + s[2] + s[3]) / 4 + Math.min(...s)) / 2 * Math.sqrt(share);
        if (score > best) { best = score; found = c; }
      }
    }
    if (!found || best < 0.12) return null;

    // Each side again, exactly: the steepest step near it at many points, and the line through those.
    const lines = found.map((a, i) => {
      const b = found[(i + 1) % 4];
      const length = Math.hypot(b[0] - a[0], b[1] - a[1]);
      const nx = (b[1] - a[1]) / length;
      const ny = -(b[0] - a[0]) / length;
      const offsets = [];
      for (let k = 2; k < 39; k++) {
        const x = a[0] + (b[0] - a[0]) * k / 40;
        const y = a[1] + (b[1] - a[1]) * k / 40;
        let steepest = 3;
        let offset = null;
        for (let d = -5; d <= 5; d += 0.5) {
          const outside = at(x + nx * (d + 1), y + ny * (d + 1));
          const inside = at(x + nx * (d - 1), y + ny * (d - 1));
          if (outside >= 0 && inside >= 0 && inside - outside > steepest) { steepest = inside - outside; offset = d; }
        }
        if (offset !== null) offsets.push([k / 40, offset]);
      }
      const plain = [nx, ny, nx * a[0] + ny * a[1]];
      if (offsets.length < 10) return plain;
      const middle = offsets.map((o) => o[1]).sort((p, q) => p - q)[offsets.length >> 1];
      const kept = offsets.filter((o) => Math.abs(o[1] - middle) <= 2);
      const mt = kept.reduce((sum, o) => sum + o[0], 0) / kept.length;
      const md = kept.reduce((sum, o) => sum + o[1], 0) / kept.length;
      const spreadOf = kept.reduce((sum, o) => sum + (o[0] - mt) ** 2, 0);
      const slope = spreadOf ? kept.reduce((sum, o) => sum + (o[0] - mt) * (o[1] - md), 0) / spreadOf : 0;
      const p = [a[0] + nx * (md - slope * mt), a[1] + ny * (md - slope * mt)];
      const q = [b[0] + nx * (md + slope * (1 - mt)), b[1] + ny * (md + slope * (1 - mt))];
      const size = Math.hypot(q[0] - p[0], q[1] - p[1]);
      const n = [(q[1] - p[1]) / size, -(q[0] - p[0]) / size];
      return [n[0], n[1], n[0] * p[0] + n[1] * p[1]];
    });
    return [0, 1, 2, 3].map((i) => {
      const p = crossing(lines[(i + 3) % 4], lines[i]) || found[i];
      return [Math.max(0, Math.min(photo.width, (p[0] + 0.5) / scale)), Math.max(0, Math.min(photo.height, (p[1] + 0.5) / scale))];
    });
  }

  /* Height ÷ width of the real page, worked out from the perspective its corners show. */
  function pageRatio(c, width, height) {
    const side = (i, j) => Math.hypot(c[i][0] - c[j][0], c[i][1] - c[j][1]);
    const measured = (side(0, 3) + side(1, 2)) / (side(0, 1) + side(3, 2));
    const m = [c[0], c[1], c[3], c[2]].map((p) => [p[0] - width / 2, p[1] - height / 2, 1]);
    const cross = (a, b) => [a[1] * b[2] - a[2] * b[1], a[2] * b[0] - a[0] * b[2], a[0] * b[1] - a[1] * b[0]];
    const dot = (a, b) => a[0] * b[0] + a[1] * b[1] + a[2] * b[2];
    const diagonal = cross(m[0], m[3]);
    const k2 = dot(diagonal, m[2]) / dot(cross(m[1], m[3]), m[2]);
    const k3 = dot(diagonal, m[1]) / dot(cross(m[2], m[3]), m[1]);
    const n2 = m[1].map((v, i) => k2 * v - m[0][i]);
    const n3 = m[2].map((v, i) => k3 * v - m[0][i]);
    const f2 = -(n2[0] * n3[0] + n2[1] * n3[1]) / (n2[2] * n3[2]);
    const size = width * width + height * height;
    if (!Number.isFinite(f2) || f2 < size * 0.1 || f2 > size * 25) return measured; // taken from straight above: nothing to correct
    const exact = Math.sqrt(((n3[0] ** 2 + n3[1] ** 2) / f2 + n3[2] ** 2) / ((n2[0] ** 2 + n2[1] ** 2) / f2 + n2[2] ** 2));
    return exact > measured * 0.7 && exact < measured * 1.4 ? exact : measured;
  }

  /* Close to a paper size: exactly that size. The paper this document is printed on gets the benefit of the doubt. */
  function snapRatio(ratio, expected) {
    const tall = ratio >= 1;
    const value = tall ? ratio : 1 / ratio;
    let snapped = value;
    if (expected && Math.abs(value / expected - 1) < 0.1) snapped = expected;
    else {
      const near = [297 / 210, 11 / 8.5, 13 / 8.5, 14 / 8.5].sort((a, b) => Math.abs(value - a) - Math.abs(value - b))[0]; // A4, Letter, Folio, Legal
      if (Math.abs(value / near - 1) < 0.04) snapped = near;
    }
    return tall ? snapped : 1 / snapped;
  }

  /* The part of the photo between the corners, as a flat page. */
  function flatten(photo, c, expected) {
    const ratio = snapRatio(pageRatio(c, photo.width, photo.height), expected);
    const side = (i, j) => Math.hypot(c[i][0] - c[j][0], c[i][1] - c[j][1]);
    const seen = Math.max(side(0, 1), side(3, 2), Math.max(side(0, 3), side(1, 2)) / ratio); // no larger than the photo shows it
    const w = Math.round(Math.min(seen, ratio >= 1 ? PAGE_WIDTH : PAGE_WIDTH / ratio));
    const h = Math.round(w * ratio);
    const page = canvasOf(w, h);
    const context = page.getContext('2d', { willReadFrequently: true });
    const out = context.createImageData(w, h);
    const from = photo.getContext('2d', { willReadFrequently: true }).getImageData(0, 0, photo.width, photo.height);
    const sw = photo.width;
    const sh = photo.height;
    const s = from.data;
    const d = out.data;
    // The perspective that takes the page's corners to the photo's.
    const [p0, p1, p2, p3] = c;
    const dx1 = p1[0] - p2[0];
    const dx2 = p3[0] - p2[0];
    const sx = p0[0] - p1[0] + p2[0] - p3[0];
    const dy1 = p1[1] - p2[1];
    const dy2 = p3[1] - p2[1];
    const sy = p0[1] - p1[1] + p2[1] - p3[1];
    const den = dx1 * dy2 - dx2 * dy1;
    const g = (sx * dy2 - dx2 * sy) / den;
    const k = (dx1 * sy - sx * dy1) / den;
    const [a, b] = [p1[0] - p0[0] + g * p1[0], p3[0] - p0[0] + k * p3[0]];
    const [e, f] = [p1[1] - p0[1] + g * p1[1], p3[1] - p0[1] + k * p3[1]];
    for (let y = 0, i = 0; y < h; y++) {
      const v = (y + 0.5) / h;
      for (let x = 0; x < w; x++, i += 4) {
        const u = (x + 0.5) / w;
        const z = g * u + k * v + 1;
        const px = Math.max(0, Math.min(sw - 1.001, (a * u + b * v + p0[0]) / z - 0.5));
        const py = Math.max(0, Math.min(sh - 1.001, (e * u + f * v + p0[1]) / z - 0.5));
        const ix = px | 0;
        const iy = py | 0;
        const fx = px - ix;
        const fy = py - iy;
        const j = (iy * sw + ix) * 4;
        const row = sw * 4;
        for (let n = 0; n < 3; n++) {
          d[i + n] = (s[j + n] * (1 - fx) + s[j + n + 4] * fx) * (1 - fy) + (s[j + n + row] * (1 - fx) + s[j + n + row + 4] * fx) * fy;
        }
        d[i + 3] = 255;
      }
    }
    context.putImageData(out, 0, 0);
    return page;
  }

  /* 'clean': the paper's own colour is measured all over the page and taken out, so shadows and yellow light go and the
     paper is white, while blue ink, seals and logos keep their colour. 'gray': the same without colours. 'photo': as taken. */
  function enhance(page, look) {
    if (look === 'photo') return page;
    const w = page.width;
    const h = page.height;
    const context = page.getContext('2d', { willReadFrequently: true });
    const picture = context.getImageData(0, 0, w, h);
    const d = picture.data;
    const cell = Math.max(6, Math.round(w / 130));
    const gw = Math.ceil(w / cell);
    const gh = Math.ceil(h / cell);
    const paper = [0, 1, 2].map((n) => {
      const map = new Float32Array(gw * gh);
      const counts = new Uint32Array(256);
      for (let y = 0; y < gh; y++) {
        for (let x = 0; x < gw; x++) {
          counts.fill(0);
          let total = 0;
          for (let j = y * cell; j < Math.min(h, (y + 1) * cell); j += 2) {
            for (let i = x * cell; i < Math.min(w, (x + 1) * cell); i += 2) { counts[d[(j * w + i) * 4 + n]]++; total++; }
          }
          let level = 255;
          for (let left = total * 0.15; level > 0 && (left -= counts[level]) > 0;) level--; // the brighter part of the cell is paper
          map[y * gw + x] = level;
        }
      }
      // A cell filled with ink takes its paper from around it (wide enough for a logo).
      const wide = spread(spread(map, gw, gh, 6, true), gw, gh, 6, false);
      return blur(wide, gw, gh);
    });
    // Contrast: near-white becomes white, and ink darker.
    const curve = new Uint8ClampedArray(1024);
    for (let i = 0; i < 1024; i++) {
      const t = Math.max(0, Math.min(1, (i / 512 - 0.12) / (0.9 - 0.12)));
      curve[i] = 255 * t ** 1.25;
    }
    for (let y = 0, i = 0; y < h; y++) {
      const gy = Math.max(0, Math.min(gh - 1.001, (y + 0.5) / cell - 0.5));
      const y0 = gy | 0;
      const fy = gy - y0;
      const y1 = Math.min(gh - 1, y0 + 1);
      for (let x = 0; x < w; x++, i += 4) {
        const gx = Math.max(0, Math.min(gw - 1.001, (x + 0.5) / cell - 0.5));
        const x0 = gx | 0;
        const fx = gx - x0;
        const x1 = Math.min(gw - 1, x0 + 1);
        for (let n = 0; n < 3; n++) {
          const map = paper[n];
          const base = (map[y0 * gw + x0] * (1 - fx) + map[y0 * gw + x1] * fx) * (1 - fy) + (map[y1 * gw + x0] * (1 - fx) + map[y1 * gw + x1] * fx) * fy;
          d[i + n] = curve[Math.min(1023, (d[i + n] / Math.max(40, base)) * 512 | 0)];
        }
        if (look === 'gray') d[i] = d[i + 1] = d[i + 2] = d[i] * 0.3 + d[i + 1] * 0.59 + d[i + 2] * 0.11;
      }
    }
    context.putImageData(picture, 0, 0);
    return page;
  }

  function turn(page, quarters) {
    if (!quarters) return page;
    const sideways = quarters % 2 === 1;
    const out = canvasOf(sideways ? page.height : page.width, sideways ? page.width : page.height);
    const context = out.getContext('2d');
    context.translate(out.width / 2, out.height / 2);
    context.rotate(quarters * Math.PI / 2);
    context.drawImage(page, -page.width / 2, -page.height / 2);
    return out;
  }

  const jpegOf = (canvas, quality) => new Promise((resolve, reject) => {
    canvas.toBlob((blob) => (blob ? resolve(blob) : reject(new Error('The page could not be saved.'))), 'image/jpeg', quality);
  });

  /* The page as a JPG of at most maxBytes: first a little less quality, then a little smaller. */
  async function encode(page, maxBytes) {
    let blob = null;
    for (const [size, quality] of [[1, 0.85], [1, 0.75], [1, 0.62], [0.8, 0.7], [0.8, 0.58], [0.65, 0.65], [0.65, 0.5], [0.5, 0.5]]) {
      let canvas = page;
      if (size < 1) {
        canvas = canvasOf(page.width * size, page.height * size);
        const context = canvas.getContext('2d');
        context.imageSmoothingQuality = 'high';
        context.drawImage(page, 0, 0, canvas.width, canvas.height);
      }
      blob = await jpegOf(canvas, quality);
      if (blob.size <= maxBytes) break;
    }
    return blob;
  }

  window.DocumentScanner = { loadPhoto, detectCorners, pageRatio, flatten, enhance, encode };

  /* ---------- The scanner page ---------- */

  const app = document.querySelector('[data-scanner]');
  if (!app) return;
  const expected = Number(app.dataset.pageRatio) || 0;
  const maxPages = Number(app.dataset.maxPages);
  const maxBytes = Number(app.dataset.maxBytes);
  const part = (name) => app.querySelector('[data-' + name + ']');
  const screens = Array.from(app.querySelectorAll('[data-screen]'));
  const status = part('scan-status');
  const pages = []; // { file, corners, found, look, turns, url }
  let shown = 0; // the page being looked at
  let editing = null; // { page, isNew, photo, corners }
  let sending = false;

  app.querySelector('[data-plain-form]').remove(); // only for a phone without JavaScript
  const show = (name) => screens.forEach((screen) => { screen.hidden = screen.dataset.screen !== name; });
  const say = (text, isError = false) => {
    status.textContent = text;
    status.hidden = !text;
    status.classList.toggle('is-error', isError);
  };
  const painted = () => new Promise((resolve) => { requestAnimationFrame(() => setTimeout(resolve, 0)); setTimeout(resolve, 150); }); // lets a message show before heavy work (the timer: a page in the background isn't drawn)

  async function render(page, limit) {
    const photo = editing?.page === page ? editing.photo : await loadPhoto(page.file);
    const flat = enhance(flatten(photo, page.corners, expected), page.look);
    return encode(turn(flat, page.turns), limit);
  }

  async function refresh(page) {
    say('Cleaning up the page…');
    await painted();
    const blob = await render(page, maxBytes);
    if (page.url) URL.revokeObjectURL(page.url);
    page.url = URL.createObjectURL(blob);
    say('');
  }

  function drawPages() {
    const page = pages[shown];
    if (!page) { show('start'); return; }
    part('page-image').src = page.url;
    part('page-image').alt = 'Page ' + (shown + 1);
    app.querySelectorAll('[data-look]').forEach((button) => button.setAttribute('aria-pressed', String(button.dataset.look === page.look)));
    part('page-strip').replaceChildren(...pages.map((item, index) => {
      const button = document.createElement('button');
      const image = document.createElement('img');
      const number = document.createElement('span');
      button.type = 'button';
      button.className = 'scan-thumb';
      button.setAttribute('aria-label', 'Show page ' + (index + 1));
      if (index === shown) button.setAttribute('aria-current', 'true');
      image.src = item.url;
      image.alt = '';
      number.textContent = index + 1;
      button.append(image, number);
      button.addEventListener('click', () => { shown = index; drawPages(); });
      return button;
    }));
    part('add-page').hidden = pages.length >= maxPages;
    part('send').textContent = pages.length === 1 ? 'Attach this page' : 'Attach ' + pages.length + ' pages';
    show('pages');
  }

  /* ---- Corners ---- */

  const stage = part('stage');
  const overlay = part('overlay');
  const preview = part('photo');
  const loupe = part('loupe');
  const handles = Array.from(app.querySelectorAll('[data-corner]'));

  function drawCorners() {
    const { photo, corners } = editing;
    const box = preview.getBoundingClientRect();
    const outer = stage.getBoundingClientRect();
    const spots = corners.map((c) => [c[0] / photo.width * box.width + box.left - outer.left, c[1] / photo.height * box.height + box.top - outer.top]);
    overlay.setAttribute('viewBox', '0 0 ' + outer.width + ' ' + outer.height);
    overlay.querySelector('polygon').setAttribute('points', spots.map((p) => p.join(',')).join(' '));
    handles.forEach((handle, i) => { handle.style.left = spots[i][0] + 'px'; handle.style.top = spots[i][1] + 'px'; });
  }

  function drawLoupe(i) {
    const { photo, corners } = editing;
    const context = loupe.getContext('2d');
    const size = loupe.width;
    const reach = Math.max(photo.width, photo.height) * 0.045;
    context.fillStyle = '#000';
    context.fillRect(0, 0, size, size);
    context.drawImage(photo, corners[i][0] - reach, corners[i][1] - reach, reach * 2, reach * 2, 0, 0, size, size);
    context.strokeStyle = '#2f7df6';
    context.lineWidth = 3;
    context.beginPath();
    for (const j of [(i + 3) % 4, (i + 1) % 4]) {
      context.moveTo(size / 2, size / 2);
      context.lineTo(size / 2 + (corners[j][0] - corners[i][0]) / reach * size / 2, size / 2 + (corners[j][1] - corners[i][1]) / reach * size / 2);
    }
    context.stroke();
    loupe.classList.toggle('is-right', corners[i][0] < photo.width / 2); // away from the finger
  }

  /* A corner stays in the photo and the shape stays a proper four-sided one. */
  function moveCorner(i, x, y) {
    const { photo, corners } = editing;
    const old = corners[i];
    corners[i] = [Math.max(0, Math.min(photo.width, x)), Math.max(0, Math.min(photo.height, y))];
    const proper = corners.every((p, k) => {
      const q = corners[(k + 1) % 4];
      const r = corners[(k + 2) % 4];
      return (q[0] - p[0]) * (r[1] - q[1]) - (q[1] - p[1]) * (r[0] - q[0]) > photo.width * photo.height * 0.002;
    });
    if (!proper) corners[i] = old;
    drawCorners();
  }

  handles.forEach((handle, i) => {
    let grip = null;
    handle.addEventListener('pointerdown', (event) => {
      const box = handle.getBoundingClientRect();
      grip = [event.clientX - box.left - box.width / 2, event.clientY - box.top - box.height / 2];
      handle.setPointerCapture(event.pointerId);
      loupe.hidden = false;
      drawLoupe(i);
      event.preventDefault();
    });
    handle.addEventListener('pointermove', (event) => {
      if (!grip) return;
      const box = preview.getBoundingClientRect();
      moveCorner(i, (event.clientX - grip[0] - box.left) / box.width * editing.photo.width, (event.clientY - grip[1] - box.top) / box.height * editing.photo.height);
      drawLoupe(i);
    });
    for (const name of ['pointerup', 'pointercancel']) handle.addEventListener(name, () => { grip = null; loupe.hidden = true; });
    handle.addEventListener('keydown', (event) => {
      const by = { ArrowLeft: [-1, 0], ArrowRight: [1, 0], ArrowUp: [0, -1], ArrowDown: [0, 1] }[event.key];
      if (!by) return;
      event.preventDefault();
      const step = editing.photo.width / 200;
      moveCorner(i, editing.corners[i][0] + by[0] * step, editing.corners[i][1] + by[1] * step);
    });
  });
  window.addEventListener('resize', () => { if (editing) drawCorners(); });

  const wholePhoto = (photo, inset) => [[inset, inset], [1 - inset, inset], [1 - inset, 1 - inset], [inset, 1 - inset]].map(([x, y]) => [x * photo.width, y * photo.height]);

  async function openCrop(page, isNew) {
    say('Finding the page…');
    await painted();
    const photo = await loadPhoto(page.file);
    if (!page.corners) {
      page.corners = detectCorners(photo);
      page.found = !!page.corners;
      page.corners = page.corners || wholePhoto(photo, 0.06);
    }
    editing = { page, isNew, photo, corners: page.corners.map((c) => c.slice()) };
    const scale = Math.min(1, 1200 / Math.max(photo.width, photo.height));
    preview.width = Math.round(photo.width * scale);
    preview.height = Math.round(photo.height * scale);
    preview.getContext('2d').drawImage(photo, 0, 0, preview.width, preview.height);
    part('crop-note').textContent = page.found ? 'Check the blue outline. Drag a corner if it isn’t on the paper’s edge.' : 'The paper’s edges aren’t clear here. Drag the four corners onto them.';
    say('');
    show('crop');
    drawCorners();
  }

  /* ---- Buttons ---- */

  app.querySelectorAll('[data-take]').forEach((input) => input.addEventListener('change', async () => {
    const files = Array.from(input.files);
    input.value = '';
    if (!files.length) return;
    if (pages.length + files.length > maxPages) { say('A scan can have up to ' + maxPages + ' pages.', true); return; }
    try {
      if (files.length === 1) {
        await openCrop({ file: files[0], corners: null, look: pages[shown]?.look || 'clean', turns: 0 }, true);
        return;
      }
      for (const file of files) { // several photos at once: each cut out by itself, to check afterwards
        const page = { file, corners: null, look: pages[0]?.look || 'clean', turns: 0 };
        say('Reading page ' + (pages.length + 1) + '…');
        await painted();
        const photo = await loadPhoto(file);
        page.corners = detectCorners(photo);
        page.found = !!page.corners;
        page.corners = page.corners || wholePhoto(photo, 0);
        await refresh(page);
        pages.push(page);
      }
      shown = pages.length - files.length;
      drawPages();
      if (pages.some((page) => !page.found)) say('Check each page: on some, the paper’s edges weren’t clear. Use Crop to fix them.', true);
    } catch {
      if (pages.length) drawPages();
      say('That photo couldn’t be read. Take it again, or choose a JPG or PNG.', true);
    }
  }));

  part('crop-use').addEventListener('click', async () => {
    const { page, isNew, corners } = editing;
    page.corners = corners;
    page.found = true;
    try {
      await refresh(page);
    } catch {
      say('The page couldn’t be cleaned up. Take the photo again.', true);
      return;
    }
    editing = null;
    if (isNew) { pages.push(page); shown = pages.length - 1; }
    drawPages();
  });
  part('crop-whole').addEventListener('click', () => { editing.corners = wholePhoto(editing.photo, 0); drawCorners(); });
  part('crop-back').addEventListener('click', () => { editing = null; say(''); drawPages(); });

  async function change(edit) {
    const page = pages[shown];
    edit(page);
    try {
      await refresh(page);
      drawPages();
    } catch {
      say('The page couldn’t be changed. Take the photo again.', true);
    }
  }
  app.querySelectorAll('[data-look]').forEach((button) => button.addEventListener('click', () => change((page) => { page.look = button.dataset.look; })));
  part('turn').addEventListener('click', () => change((page) => { page.turns = (page.turns + 1) % 4; }));
  part('crop').addEventListener('click', () => openCrop(pages[shown], false));
  part('delete').addEventListener('click', () => {
    if (!window.confirm('Remove page ' + (shown + 1) + '?')) return;
    URL.revokeObjectURL(pages[shown].url);
    pages.splice(shown, 1);
    shown = Math.max(0, Math.min(shown, pages.length - 1));
    drawPages();
  });

  part('send').addEventListener('click', async () => {
    if (sending) return;
    sending = true;
    app.inert = true;
    try {
      const data = new FormData();
      data.append('_token', app.dataset.token);
      for (let i = 0; i < pages.length; i++) {
        say('Preparing page ' + (i + 1) + ' of ' + pages.length + '…');
        await painted();
        data.append('pages[]', await render(pages[i], Math.floor(maxBytes / pages.length)), 'page-' + (i + 1) + '.jpg');
      }
      say('Attaching…');
      const response = await fetch(window.location.href, { method: 'POST', body: data, credentials: 'same-origin', redirect: 'manual' });
      if (response.type === 'opaqueredirect') { window.location.replace('coe-scan?attached=1'); return; } // attached: that page shows it once
      const answer = new DOMParser().parseFromString(await response.text(), 'text/html').querySelector('[role="alert"]');
      say(answer?.textContent || 'The scan couldn’t be attached. Try again.', true);
    } catch {
      say('No connection just now. Your pages are still here: try again.', true);
    }
    sending = false;
    app.inert = false;
  });
  window.addEventListener('beforeunload', (event) => { if (pages.length && !sending) event.preventDefault(); });
  show('start');
})();
