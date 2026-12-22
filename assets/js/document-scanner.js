/* The phone's document scanner (views/pages/coe-scan.php), for a signed COE or Special Order. Each photo's paper is found
   and cut out, straightened to a flat page, lined up by its text (level and upright, even when the paper's edges can't be seen)
   and cleaned (shadows gone, white paper, dark ink). Pages can be added, turned,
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

  /* Each pixel becomes the largest (or smallest) of its neighbours within r, one direction at a time. Running bests from
     both ends of blocks as wide as the neighbourhood, so a large r takes no longer than a small one. */
  function spread(source, w, h, r, largest) {
    const size = 2 * r + 1;
    const worst = largest ? -Infinity : Infinity;
    let from = source;
    for (const [step, count, lineStep, lines] of [[1, w, w, h], [w, h, 1, w]]) {
      const to = new Float32Array(from.length);
      const length = Math.ceil((count + 2 * r) / size) * size;
      const line = new Float32Array(length);
      const left = new Float32Array(length);
      const right = new Float32Array(length);
      for (let n = 0; n < lines; n++) {
        const start = n * lineStep;
        line.fill(worst);
        for (let i = 0; i < count; i++) line[i + r] = from[start + i * step];
        for (let i = 0; i < length; i++) {
          const v = line[i];
          left[i] = i % size === 0 || (largest ? v > left[i - 1] : v < left[i - 1]) ? v : left[i - 1];
        }
        for (let i = length - 1; i >= 0; i--) {
          const v = line[i];
          right[i] = i % size === size - 1 || (largest ? v > right[i + 1] : v < right[i + 1]) ? v : right[i + 1];
        }
        for (let i = 0; i < count; i++) {
          const a = right[i];
          const b = left[i + 2 * r];
          to[start + i * step] = largest ? (a > b ? a : b) : (a < b ? a : b);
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
    // The page's sides are sought in two directions at right angles, a quarter turn wide each: first about upright (base 0),
    // then about 45° (base 45), for a page lying diagonally.
    const strongest = (upright, base) => {
      const lines = [];
      const taken = [];
      const angles = Array.from({ length: 180 }, (_, t) => t).filter((t) => {
        const off = Math.abs(((t - base - (upright ? 0 : 90)) % 180 + 270) % 180 - 90);
        return off <= 42;
      });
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
      if (base) return lines;
      return lines.concat(upright ? [[1, 0, 0], [1, 0, w - 1]] : [[0, 1, 0], [0, 1, h - 1]]);
    };
    // How far a line is from the middle of the photo, along the direction its family faces.
    const across = (line, facing) => (line[2] - line[0] * w / 2 - line[1] * h / 2) / (line[0] * Math.cos(facing) + line[1] * Math.sin(facing));
    const pairs = (lines, facing, least) => {
      const sorted = lines.map((line) => [across(line, facing), line]).sort((a, b) => a[0] - b[0]);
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
    for (const base of [0, 45]) {
      if (base && best > 0.45) break; // clearly found already
      const facing = base * Math.PI / 180;
      const uprights = pairs(strongest(true, base), facing, (base ? Math.min(w, h) : w) * 0.25);
      for (const [top, bottom] of pairs(strongest(false, base), facing + Math.PI / 2, (base ? Math.min(w, h) : h) * 0.25)) for (const [left, right] of uprights) {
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

  /* The perspective that takes a page's points (0 to 1 across and down) to the photo's, from its corners:
     [a, b, c, e, f, g, k, m] in x = (a·u + b·v + c) / (k·u + m·v + 1), y = (e·u + f·v + g) / (the same). */
  function perspective([p0, p1, p2, p3]) {
    const dx1 = p1[0] - p2[0];
    const dx2 = p3[0] - p2[0];
    const sx = p0[0] - p1[0] + p2[0] - p3[0];
    const dy1 = p1[1] - p2[1];
    const dy2 = p3[1] - p2[1];
    const sy = p0[1] - p1[1] + p2[1] - p3[1];
    const den = dx1 * dy2 - dx2 * dy1;
    const k = (sx * dy2 - dx2 * sy) / den;
    const m = (dx1 * sy - sx * dy1) / den;
    return [p1[0] - p0[0] + k * p1[0], p3[0] - p0[0] + m * p3[0], p0[0], p1[1] - p0[1] + k * p1[1], p3[1] - p0[1] + m * p3[1], p0[1], k, m];
  }

  const insideOf = (corners, slack) => {
    const sides = corners.map((p, i) => {
      const q = corners[(i + 1) % 4];
      const length = Math.hypot(q[0] - p[0], q[1] - p[1]) || 1;
      return [-(q[1] - p[1]) / length, (q[0] - p[0]) / length, ((q[1] - p[1]) * p[0] - (q[0] - p[0]) * p[1]) / length + slack];
    });
    return (x, y) => sides.every((side) => side[0] * x + side[1] * y + side[2] >= 0);
  };

  /* The part of the photo between the corners, as a flat page. ratio: its height ÷ width, when known. paper: the page's own
     outline, when the corners were moved to line up the text; what is outside it, or outside the photo, is left see-through (enhance makes it white). */
  function flatten(photo, c, expected, { ratio = snapRatio(pageRatio(c, photo.width, photo.height), expected), paper = null, width = PAGE_WIDTH } = {}) {
    const side = (i, j) => Math.hypot(c[i][0] - c[j][0], c[i][1] - c[j][1]);
    const seen = Math.max(side(0, 1), side(3, 2), Math.max(side(0, 3), side(1, 2)) / ratio); // no larger than the photo shows it
    const w = Math.max(1, Math.round(Math.min(seen, ratio >= 1 ? width : width / ratio)));
    const h = Math.max(1, Math.round(w * ratio));
    const page = canvasOf(w, h);
    const context = page.getContext('2d', { willReadFrequently: true });
    const out = context.createImageData(w, h);
    const from = photo.getContext('2d', { willReadFrequently: true }).getImageData(0, 0, photo.width, photo.height);
    const sw = photo.width;
    const sh = photo.height;
    const s = from.data;
    const d = out.data;
    const [a, b, x0, e, f, y0, k, m] = perspective(c);
    const inside = paper && insideOf(paper, -1);
    for (let y = 0, i = 0; y < h; y++) {
      const v = (y + 0.5) / h;
      for (let x = 0; x < w; x++, i += 4) {
        const u = (x + 0.5) / w;
        const z = k * u + m * v + 1;
        const atX = (a * u + b * v + x0) / z - 0.5;
        const atY = (e * u + f * v + y0) / z - 0.5;
        if (inside && (atX < -1 || atY < -1 || atX > sw || atY > sh || !inside(atX, atY))) {
          continue;
        }
        d[i + 3] = 255;
        const px = Math.max(0, Math.min(sw - 1.001, atX));
        const py = Math.max(0, Math.min(sh - 1.001, atY));
        const ix = px | 0;
        const iy = py | 0;
        const fx = px - ix;
        const fy = py - iy;
        const j = (iy * sw + ix) * 4;
        const row = sw * 4;
        for (let n = 0; n < 3; n++) {
          d[i + n] = (s[j + n] * (1 - fx) + s[j + n + 4] * fx) * (1 - fy) + (s[j + n + row] * (1 - fx) + s[j + n + row + 4] * fx) * fy;
        }
      }
    }
    context.putImageData(out, 0, 0);
    return page;
  }

  /* ---------- Lining a page up by its text ---------- */

  /* The writing on a page: its dark marks thinner than a few millimetres, as [x, y] points from the page's middle.
     Edges of the paper, shadows and the table aren't such marks. Each point is nudged within its pixel, or the pixel grid
     itself would look like rows. */
  function writingOn(page) {
    const w = page.width;
    const h = page.height;
    const rgba = page.getContext('2d', { willReadFrequently: true }).getImageData(0, 0, w, h).data;
    const gray = new Float32Array(w * h);
    for (let i = 0; i < gray.length; i++) gray[i] = rgba[i * 4 + 3] ? rgba[i * 4] * 0.3 + rgba[i * 4 + 1] * 0.59 + rgba[i * 4 + 2] * 0.11 : 255;
    const r = Math.max(3, Math.round(Math.min(w, h) / 140));
    const filled = spread(spread(gray, w, h, r, true), w, h, r, false);
    const points = [];
    const edge = r + 2;
    for (let y = edge; y < h - edge; y++) {
      for (let x = edge; x < w - edge; x++) {
        const i = y * w + x;
        if (filled[i] > 70 && gray[i] < filled[i] * 0.72) points.push([x - w / 2, y - h / 2]);
      }
    }
    const every = Math.max(1, points.length / 24000); // enough to go by
    let nudge = 1;
    const within = () => (nudge = nudge * 16807 % 2147483647) / 2147483647 - 0.5;
    const kept = [];
    for (let i = 0; i < points.length; i += every) { const p = points[i | 0]; kept.push([p[0] + within(), p[1] + within()]); }
    return kept;
  }

  /* How sharply the points fall into rows when the page is turned by an angle (degrees): lines of text give full and empty rows. */
  function sharpness(points, angle) {
    const sin = Math.sin(angle * Math.PI / 180);
    const cos = Math.cos(angle * Math.PI / 180);
    const bins = new Float32Array(4000);
    for (const p of points) bins[Math.round(p[1] * cos - p[0] * sin) + 2000]++;
    let sum = 0;
    for (let i = 1; i < bins.length; i++) sum += (bins[i] - bins[i - 1]) ** 2;
    return sum;
  }

  /* The angle between from and to at which the points fall into the sharpest rows, and how much it stands out. */
  function rowAngle(points, from, to, coarse) {
    const scores = [];
    for (let angle = from; angle <= to; angle += coarse) scores.push([sharpness(points, angle), angle]);
    const middle = scores.map((s) => s[0]).sort((a, b) => a - b)[scores.length >> 1];
    let best = scores.reduce((a, b) => (b[0] > a[0] ? b : a));
    for (let by = coarse / 2; by > 0.03; by /= 2) {
      for (const angle of [best[1] - by, best[1] + by]) {
        const score = sharpness(points, angle);
        if (score > best[0]) best = [score, angle];
      }
    }
    return { angle: best[1], score: best[0], clear: best[0] / (middle || 1) };
  }

  /* How rows still lean, as slopes at the page's top and bottom (size: its height): the two values that make them sharpest,
     tried together over all the points. Turned points (x and y swapped) give the lean of columns: the letters' upright
     strokes and the margins. null when nothing stands out. */
  function leanOf(points, size, reach, least = 1.3) {
    const bins = new Float32Array(4000);
    const score = (list, middle, change) => {
      bins.fill(0);
      for (const p of list) bins[Math.round(p[1] - (middle + change * p[1] / size) * p[0]) + 2000]++;
      let sum = 0;
      for (let i = 1; i < 4000; i++) sum += (bins[i] - bins[i - 1]) ** 2;
      return sum;
    };
    const few = points.filter((_, i) => i % 4 === 0);
    const step = 0.01;
    const scores = [];
    let best = [0, 0, 0];
    for (let middle = -reach; middle <= reach + 1e-6; middle += step) {
      for (let change = -reach; change <= reach + 1e-6; change += step * 2) {
        const value = score(few, middle, change);
        scores.push(value);
        if (value > best[0]) best = [value, middle, change];
      }
    }
    const clear = best[0] / (scores.sort((a, b) => a - b)[scores.length >> 1] || 1);
    best[0] = score(points, best[1], best[2]);
    for (let by = step; by > 0.0008; by /= 2) {
      for (const [a, b] of [[-1, 0], [1, 0], [0, -2], [0, 2], [-1, -2], [1, 2], [-1, 2], [1, -2]]) {
        const [middle, change] = [best[1] + a * by, best[2] + b * by];
        const value = score(points, middle, change);
        if (value > best[0]) best = [value, middle, change];
      }
    }
    const [value, middle, change] = best;
    if (clear < least || value < score(points, 0, 0) * 1.05) return null;
    return [middle - change / 2, middle + change / 2];
  }

  /* The lines of level text: { ys: how many points each row of pixels has, points }, top to bottom. */
  function textLines(points) {
    const rows = new Float32Array(4000);
    for (const p of points) rows[Math.round(p[1]) + 2000]++;
    const some = Array.from(rows).filter((n) => n > 0).sort((a, b) => a - b);
    if (!some.length) return [];
    const least = some[Math.floor(some.length * 0.9)] * 0.06;
    const lines = [];
    const lineAt = new Int16Array(4000).fill(-1);
    for (let i = 0; i < 4000; i++) {
      if (rows[i] <= least) continue;
      let end = i;
      while (rows[end] > least) end++;
      if (end - i >= 6 && end - i <= 45) {
        lineAt.fill(lines.length, i, end);
        lines.push({ ys: rows.slice(i, end), points: [] });
      }
      i = end;
    }
    for (const p of points) {
      const line = lineAt[Math.round(p[1]) + 2000];
      if (line >= 0) lines[line].points.push(p);
    }
    return lines.filter((line) => line.points.length > 40);
  }

  /* The margins of level text: the straight line most text lines start at (left) and end at (right), as
     { slope, at, count }: x = at + slope·y, and how many lines keep to it. */
  function marginsOf(lines, reach) {
    return [false, true].map((right) => {
      const ends = lines.map((line) => {
        const xs = line.points.map((p) => p[0]).sort((a, b) => a - b);
        const k = Math.min(2, xs.length - 1); // not a lone speck
        const ys = line.points.reduce((sum, p) => sum + p[1], 0) / line.points.length;
        return [right ? xs[xs.length - 1 - k] : xs[k], ys];
      });
      let best = { slope: 0, at: 0, count: 0, miss: Infinity };
      for (let i = 0; i < ends.length; i++) {
        for (let j = i + 1; j < ends.length; j++) {
          const apart = ends[j][1] - ends[i][1];
          const slope = (ends[j][0] - ends[i][0]) / apart;
          if (apart < 60 || Math.abs(slope) > reach) continue;
          const at = ends[i][0] - slope * ends[i][1];
          let count = 0;
          let miss = 0;
          for (const [x, y] of ends) {
            const off = Math.abs(x - at - slope * y);
            if (off <= 4) { count++; miss += off; }
          }
          if (count > best.count || (count === best.count && miss < best.miss)) best = { slope, at, count, miss };
        }
      }
      const on = ends.filter(([x, y]) => Math.abs(x - best.at - best.slope * y) <= 4);
      if (on.length > 2) { // the line through all of them
        const mx = on.reduce((sum, p) => sum + p[0], 0) / on.length;
        const my = on.reduce((sum, p) => sum + p[1], 0) / on.length;
        const spreadOf = on.reduce((sum, p) => sum + (p[1] - my) ** 2, 0);
        if (spreadOf) best.slope = on.reduce((sum, p) => sum + (p[1] - my) * (p[0] - mx), 0) / spreadOf;
        best.at = mx - best.slope * my;
      }
      return best;
    });
  }

  /* How columns lean, as slopes at the page's left and right, from its margins. With only one clear margin the other is
     taken to lean the opposite way, as when a page is photographed from above or below its middle. */
  function marginLean(lines, w, reach) {
    const clear = marginsOf(lines, reach).filter((margin) => margin.count >= 5 && margin.count >= lines.length * 0.3 && Math.abs(margin.at) > w * 0.12);
    if (!clear.length) return null;
    const [a, b] = clear.length === 2 ? clear : [clear[0], { slope: -clear[0].slope, at: -clear[0].at }];
    if (Math.abs(b.at - a.at) < w * 0.3) return null;
    const per = (b.slope - a.slope) / (b.at - a.at);
    const slopes = [a.slope + per * (-w / 2 - a.at), a.slope + per * (w / 2 - a.at)];
    return slopes.some((slope) => Math.abs(slope) > 0.35) ? null : slopes;
  }

  /* Whether level text is upside down. Letters reach above their line (b, d, h, capitals) more often than below it
     (g, p, y), and lines start at one margin but end anywhere. */
  function isUpsideDown(lines) {
    if (lines.length < 5) return false;
    let above = 0;
    let below = 0;
    for (const { ys } of lines) {
      const peak = Math.max(...ys);
      const total = ys.reduce((sum, n) => sum + n, 0);
      let first = 0;
      let last = ys.length - 1;
      while (ys[first] < peak * 0.6) above += ys[first++] / total;
      while (ys[last] < peak * 0.6) below += ys[last--] / total;
    }
    const letters = (above - below) / (above + below || 1);
    const [left, right] = marginsOf(lines, 0.02);
    const margins = (left.count - right.count) / lines.length;
    return letters + margins < -0.15;
  }

  /* Whether a side of the outline is just the picture's border: the page runs out of it, or its real edge wasn't seen. */
  function onBorder(photo, corners) {
    const near = Math.max(photo.width, photo.height) * 0.012;
    return corners.some((p, i) => {
      const q = corners[(i + 1) % 4];
      return [0, 1].some((axis) => {
        const end = axis ? photo.height : photo.width;
        return (p[axis] < near && q[axis] < near) || (p[axis] > end - near && q[axis] > end - near);
      });
    });
  }

  /* Corners for a level, upright page. paper: the page's outline in the photo; found: whether it is really the paper's edges
     (else it is the whole photo). Returns { corners, ratio, paper, sure }: paper is what to keep, sure when there was enough
     text to go by. */
  function align(photo, paper, found, expected) {
    const small = Math.min(1, 1500 / Math.max(photo.width, photo.height));
    const copy = canvasOf(photo.width * small, photo.height * small);
    const context = copy.getContext('2d', { willReadFrequently: true });
    context.imageSmoothingQuality = 'high';
    context.drawImage(photo, 0, 0, copy.width, copy.height);
    let outline = paper.map((p) => [p[0] * small, p[1] * small]);
    let corners = outline;
    if (onBorder(copy, outline)) {
      // The picture's own border says nothing about how the page lies: only the text counts. The outline still cuts away
      // the table, unless there is writing outside it.
      found = false;
      const box = (list) => {
        const [x0, x1, y0, y1] = [[0, Math.min], [0, Math.max], [1, Math.min], [1, Math.max]].map(([axis, pick]) => pick(...list.map((p) => p[axis])));
        return [[x0, y0], [x1, y0], [x1, y1], [x0, y1]];
      };
      const inside = insideOf(outline, 0);
      const marks = writingOn(copy);
      const lost = marks.filter(([x, y]) => !inside(x + copy.width / 2, y + copy.height / 2)).length;
      if (lost > marks.length * 0.01) outline = [[0, 0], [copy.width, 0], [copy.width, copy.height], [0, copy.height]];
      corners = box(outline);
    }
    const span = (i, j) => Math.hypot(corners[i][0] - corners[j][0], corners[i][1] - corners[j][1]);
    let ratio = found ? snapRatio(pageRatio(outline, copy.width, copy.height), expected) : (span(0, 3) + span(1, 2)) / (span(0, 1) + span(3, 2));
    const result = (sure) => ({ corners: corners.map((p) => [p[0] / small, p[1] / small]), ratio, paper: outline.map((p) => [p[0] / small, p[1] / small]), sure });
    // The page as first cut out; from here only its size and its points move.
    const page = flatten(copy, corners, 0, { ratio, paper: outline, width: 1000 });
    let w = page.width;
    let h = page.height;
    let points = writingOn(page);
    // New corners, given in pixels from the page's middle; the page takes the size nw × nh.
    const move = (spots, nw, nh) => {
      const [a, b, x0, e, f, y0, k, m] = perspective(corners);
      corners = spots.map(([x, y]) => {
        const u = x / w + 0.5;
        const v = y / h + 0.5;
        const z = k * u + m * v + 1;
        return [(a * u + b * v + x0) / z, (e * u + f * v + y0) / z];
      });
      // The same for the points, the other way: from the old page to the new one.
      const [A, B, C, D, E, F, G, H] = perspective(spots);
      const back = [E - F * H, C * H - B, B * F - C * E, F * G - D, A - C * G, C * D - A * F, D * H - E * G, B * G - A * H, A * E - B * D];
      points = points.map(([x, y]) => {
        const z = back[6] * x + back[7] * y + back[8];
        return [((back[0] * x + back[1] * y + back[2]) / z - 0.5) * nw, ((back[3] * x + back[4] * y + back[5]) / z - 0.5) * nh];
      });
      w = nw;
      h = nh;
      ratio = h / w;
    };

    if (points.length < 1500) return result(false);
    const all = rowAngle(points, -90, 89, 1);
    const across = rowAngle(points, all.angle + 80, all.angle + 100, 1); // the other way: a table's lines run both ways
    let angle = all.angle;
    if (all.clear < 1.3) return result(false);
    if (Math.abs(angle) > 45 && all.score < across.score * 1.15 && ratio >= 1 && expected > 1) angle = across.angle; // not clear which: the paper is tall
    angle = ((angle + 90) % 180 + 180) % 180 - 90;
    let quarters = 0;
    if (angle > 45) { quarters = 1; angle -= 90; } else if (angle < -45) { quarters = 3; angle += 90; }
    if (quarters) {
      corners = corners.map((_, i) => corners[(i + quarters) % 4]);
      points = points.map(([x, y]) => (quarters === 1 ? [y, -x] : [-y, x]));
      [w, h] = [h, w];
      ratio = h / w;
    }
    if (Math.abs(angle) > 0.2) {
      const sin = Math.sin(angle * Math.PI / 180);
      const cos = Math.cos(angle * Math.PI / 180);
      const grow = !found || Math.abs(angle) > 8; // keep everything in the picture
      const nw = grow ? w * cos + h * Math.abs(sin) : w;
      const nh = grow ? h * cos + w * Math.abs(sin) : h;
      move([[-1, -1], [1, -1], [1, 1], [-1, 1]].map(([x, y]) => [(x * nw * cos - y * nh * sin) / 2, (x * nw * sin + y * nh * cos) / 2]), nw, nh);
    }

    // What is left of the camera's angle: rows that lean differently at the top and the bottom, and letters that lean
    // differently on the left and the right.
    for (let round = 0; round < 4; round++) {
      const reach = round ? 0.06 : found ? 0.08 : 0.24;
      const rows = leanOf(points, h, reach);
      // The paper's own edges, when found, tell the upright direction better than letters do.
      const columns = found ? null : leanOf(points.map(([x, y]) => [y, x]), w, reach, 2) || (round || !rows ? marginLean(textLines(points), w, 0.3) : null);
      if (!rows && !(columns && columns.some((slope) => Math.abs(slope) > 0.004))) break;
      // Rows: y = ±h/2 + slope·x. Columns: x = ±w/2 + slope·y.
      const meet = (x, y) => {
        const row = rows ? rows[y < 0 ? 0 : 1] : 0;
        const column = columns ? columns[x < 0 ? 0 : 1] : 0;
        const px = (x * w / 2 + column * y * h / 2) / (1 - row * column);
        return [px, y * h / 2 + row * px];
      };
      const spots = [meet(-1, -1), meet(1, -1), meet(1, 1), meet(-1, 1)];
      move(spots, w, h);
    }

    if (isUpsideDown(textLines(points))) corners = corners.map((_, i) => corners[(i + 2) % 4]);
    return result(true);
  }

  /* 'clean': the paper's own colour is measured all over the page and taken out, so shadows and yellow light go and the
     paper is white, while blue ink, seals and logos keep their colour. 'gray': the same without colours. 'photo': as taken. */
  function enhance(page, look) {
    const w = page.width;
    const h = page.height;
    const context = page.getContext('2d', { willReadFrequently: true });
    if (look === 'photo') {
      context.globalCompositeOperation = 'destination-over';
      context.fillStyle = '#fff';
      context.fillRect(0, 0, w, h);
      context.globalCompositeOperation = 'source-over';
      return page;
    }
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
            for (let i = x * cell; i < Math.min(w, (x + 1) * cell); i += 2) {
              const at = (j * w + i) * 4;
              if (d[at + 3]) { counts[d[at + n]]++; total++; }
            }
          }
          let level = total ? 255 : 0; // nothing of the page here
          for (let left = total * 0.15; total && level > 0 && (left -= counts[level]) > 0;) level--; // the brighter part of the cell is paper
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
        if (!d[i + 3]) { d[i] = d[i + 1] = d[i + 2] = d[i + 3] = 255; continue; }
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

  window.DocumentScanner = { loadPhoto, detectCorners, pageRatio, flatten, align, enhance, encode };

  /* ---------- The scanner page ---------- */

  const app = document.querySelector('[data-scanner]');
  if (!app) return;
  const expected = Number(app.dataset.pageRatio) || 0;
  const maxPages = Number(app.dataset.maxPages);
  const maxBytes = Number(app.dataset.maxBytes);
  const part = (name) => app.querySelector('[data-' + name + ']');
  const screens = Array.from(app.querySelectorAll('[data-screen]'));
  const status = part('scan-status');
  const pages = []; // { file, corners, found, aligned, look, turns, url }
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
    if (!page.aligned) page.aligned = align(photo, page.corners, page.found, expected); // once for each outline
    const { corners, ratio, paper } = page.aligned;
    const flat = enhance(flatten(photo, corners, expected, { ratio, paper }), page.look);
    return encode(turn(flat, page.turns), limit);
  }

  async function refresh(page) {
    say('Straightening the page…');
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

  /* Finds the paper in a new photo; without clear edges, the whole photo is used and lined up by its text. */
  async function readPage(page) {
    const photo = await loadPhoto(page.file);
    const outline = detectCorners(photo);
    page.corners = outline || wholePhoto(photo, 0);
    page.found = !!outline && !onBorder(photo, outline); // the picture's border isn't the paper's edge
    page.aligned = align(photo, page.corners, page.found, expected);
  }

  async function openCrop(page, isNew) {
    say('Opening the photo…');
    await painted();
    const photo = await loadPhoto(page.file);
    if (!page.found && areaOf(page.corners) >= photo.width * photo.height * 0.9) page.corners = wholePhoto(photo, 0.06);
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
      const first = pages.length;
      for (const file of files) { // each is cut out and lined up by itself, to check afterwards
        const page = { file, corners: null, look: pages[shown]?.look || 'clean', turns: 0 };
        say('Reading page ' + (pages.length + 1) + '…');
        await painted();
        await readPage(page);
        if (files.length === 1 && !page.found && !page.aligned.sure) { await openCrop(page, true); return; } // neither edges nor text: by hand
        await refresh(page);
        pages.push(page);
      }
      shown = first;
      drawPages();
      if (pages.slice(first).some((page) => !page.found)) say('The paper’s edges weren’t clear, so the page was lined up by its text. Use Crop to cut away the background.');
    } catch {
      if (pages.length) drawPages();
      say('That photo couldn’t be read. Take it again, or choose a JPG or PNG.', true);
    }
  }));

  part('crop-use').addEventListener('click', async () => {
    const { page, isNew, corners } = editing;
    page.corners = corners;
    const { photo } = editing;
    page.found = areaOf(corners) < photo.width * photo.height * 0.98; // the whole photo isn't the paper's outline: only its text counts
    page.aligned = null;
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
