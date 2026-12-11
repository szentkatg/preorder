"""Offline catalogue analysis. Only a server-generated request file is accepted.

No OCR, network access or master-data writes. Results are proposals for review.
Run in a restricted background worker, never in the HTTP request process.
"""
import argparse
import importlib.metadata
import json
import math
import shutil
import tempfile
import re
import warnings
from pathlib import Path

import pypdfium2 as pdfium
from PIL import Image, ImageChops, ImageOps

Image.MAX_IMAGE_PIXELS = 40_000_000
warnings.simplefilter("error", Image.DecompressionBombWarning)


def normalized(value):
    return re.sub(r"[\s_\-]+", "", value.upper())


def pattern(value):
    chars = list(normalized(value))
    # Formatting separators may occur within a code, but never concatenate a
    # model at the top of a page with its distant footer or another text row.
    return re.compile(
        r"(?<![A-Z0-9])" + r"(?:[^\S\r\n]|[_\-])*".join(re.escape(c) for c in chars) + r"(?![A-Z0-9])", re.I)


def center(box):
    return ((box[0] + box[2]) / 2, (box[1] + box[3]) / 2)


def distance(first, second):
    a, b = center(first), center(second)
    return math.hypot(a[0] - b[0], a[1] - b[1])


def color_below_image(image_box, labels):
    """PDF coordinates grow upwards: captions must sit just below the image."""
    left, bottom, right, top = image_box
    margin = max(6, min(12, (right - left) * .08))
    candidates = []
    for label in labels:
        box = label['box']
        gap = bottom - box[3]
        if not -1 <= gap <= 36 or not left - margin <= center(box)[0] <= right + margin:
            continue
        candidates.append(dict(label, gap=max(0, gap)))
    if not candidates:
        return {'source': 'caption_below', 'status': 'missing', 'color_id': None}
    closest_gap = min(c['gap'] for c in candidates)
    closest_line = [c for c in candidates if c['gap'] <= closest_gap + 2]
    color_ids = {c['color_id'] for c in closest_line}
    if len(color_ids) != 1:
        return {'source': 'caption_below', 'status': 'ambiguous', 'color_id': None,
                'candidate_color_ids': sorted(color_ids)}
    chosen = min(closest_line, key=lambda c: (c['gap'], abs(center(c['box'])[0] - center(image_box)[0])))
    return {'source': 'caption_below', 'status': 'identified', 'color_id': chosen['color_id'],
            'box': chosen['box'], 'vertical_gap': round(chosen['gap'], 3)}


def standalone_color_label(textpage, box, name):
    # Do not mistake "COLORS: offwhite, black" or another paragraph for a caption.
    nearby = textpage.get_text_bounded(box[0] - 8, box[1] - 1, box[2] + 8, box[3] + 1)
    return normalized(nearby.strip()) == normalized(name)


def model_code_without_season(value):
    code = normalized(value)
    base = re.sub(r'[WS][0-9]{2}$', '', code)
    return base if base != code and len(base) >= 4 else None


def filename_identity(name, products):
    """Use unique filename facts independently, never replace them with a visual guess."""
    stem = Path(name).stem.upper()
    compact = normalized(stem)
    # Studio filenames often wrap identity in underscore-delimited text, e.g.
    # IMG_123-prefix-EMIRO-W27-front_BLACK_01.jpg. Inspect those fields separately;
    # never join unrelated fields to manufacture a model name/code.
    fields = [normalized(part) for part in stem.split('_') if part] if '_' in stem else []
    def field_contains(value):
        value = normalized(value or '')
        return bool(value) and any(value == field or (len(value) >= 4 and
            re.search(re.escape(value) + r'(?![0-9])', field)) for field in fields)

    def matches_code(product, value, without_season=False):
        code = normalized(value)
        if not code:
            return False
        boundary = pattern(code)
        if without_season:
            # An explicit but different season is not a seasonless filename.
            # The full-code pass already handles a matching W27 / S27 suffix.
            boundary = re.compile(boundary.pattern + r'(?![\s_-]*[WS][0-9]{2}(?![A-Z0-9]))', re.I)
        structured = any(compact == code + normalized(color['name']) or
                         (compact.startswith(code + normalized(color['name'])) and
                          compact[len(code + normalized(color['name'])):].isdigit())
                         for color in product['colors'] if normalized(color['name']))
        return bool(boundary.search(stem) or structured or (not without_season and field_contains(value)))

    models = [product for product in products if matches_code(product, product['model_code'])]
    model_source = 'code'
    if not models:
        model_source = 'code_without_season'
        # products is the server-scoped catalogue snapshot (season/brand/sheet).
        # Keep all matches: collisions must stay ambiguous, even if a name fits.
        for product in products:
            base = model_code_without_season(product['model_code'])
            if base and matches_code(product, base, without_season=True):
                models.append(product)
    if not models:
        model_source = 'name'
        models = [product for product in products if normalized(product.get('name') or '') and
                  (any(pattern(product['name']).search(part) for part in stem.split('_')) or field_contains(product['name']))]
    result = {'model_identified': len(models) == 1, 'color_identified': False,
              'product_id': models[0]['id'] if len(models) == 1 else None, 'color_id': None,
              'model_source': model_source if len(models) == 1 else None, 'issues': []}
    if len(models) > 1:
        result['issues'].append('A fájlnév több modellre illeszkedik.')
    if len(models) != 1:
        names = {}
        for product in products:
            for color in product['colors']:
                if normalized(color['name']) and pattern(color['name']).search(stem):
                    names.setdefault(normalized(color['name']), []).append(
                        {'product_id': product['id'], 'color_id': color['id'], 'name': color['name']})
        if len(names) == 1:
            targets = next(iter(names.values()))
            result.update(color_identified=True, color_name=targets[0]['name'], color_targets=targets)
        elif len(names) > 1:
            result['issues'].append('A fájlnév több színre illeszkedik.')
        return result
    product = models[0]
    # Remove the model first: digits in the model must not masquerade as colour codes.
    matched_code = model_code_without_season(product['model_code']) if model_source == 'code_without_season' else product['model_code']
    rest = pattern(matched_code).sub(' ', stem)
    rest = '_'.join(normalized(part).replace(normalized(matched_code), '')
                    .replace(normalized(product.get('name', '')), '') if product.get('name') else
                    normalized(part).replace(normalized(matched_code), '')
                    for part in rest.split('_'))
    colors = []
    for color in product['colors']:
        color_name = normalized(color['name'])
        structured = color_name and (normalized(rest) == color_name or
                                     (normalized(rest).startswith(color_name) and
                                      normalized(rest)[len(color_name):].isdigit()))
        if (color_name and pattern(color['name']).search(rest)) or structured or (
                color.get('code') and pattern(color['code']).search(rest)):
            colors.append(color)
    if len(colors) == 1:
        result.update(color_identified=True, color_id=colors[0]['id'], color_name=colors[0]['name'])
    elif len(colors) > 1:
        result['issues'].append('A fájlnév több színre illeszkedik.')
    return result


class ModelBackground:
    """Conservative photo-overlay detection; never OCR or a white-only test."""
    def __init__(self, page, max_pixels):
        self.page, self.max_pixels = page, max_pixels
        self.image, self.bounds, self.failed = None, None, False
        self.cache = {}

    def close(self):
        if self.image is not None:
            self.image.close()

    @staticmethod
    def statistics(pixels):
        if len(pixels) < 20:
            return None
        channels = [sorted(pixel[c] for pixel in pixels) for c in range(3)]
        median = [values[len(values) // 2] for values in channels]
        uniform = sum(max(abs(pixel[c] - median[c]) for c in range(3)) <= 18 for pixel in pixels) / len(pixels)
        bins = {}
        for pixel in pixels:
            key = tuple(value // 24 for value in pixel)
            bins[key] = bins.get(key, 0) + 1
        # Ignore isolated antialiasing pixels and JPEG noise.
        colors = sum(count >= max(2, len(pixels) * .005) for count in bins.values())
        spread = max(values[int(len(values) * .9)] - values[int(len(values) * .1)] for values in channels)
        return {'uniform': round(uniform, 3), 'colors': colors, 'spread': spread}

    def classify(self, box):
        key = tuple(box)
        if key not in self.cache:
            try:
                self.cache[key] = self.inspect(box)
            except Exception:
                # Unsupported layouts/render failures must never hide a model.
                self.failed = True
                self.cache[key] = {'status': 'review', 'reason': 'A felirat háttere nem vizsgálható biztosan; a találatot megtartottuk.'}
        return self.cache[key]

    def inspect(self, box):
        if not all(math.isfinite(value) for value in box) or box[2] <= box[0] or box[3] <= box[1]:
            return {'status': 'review', 'reason': 'A felirat helyzete bizonytalan; a találatot megtartottuk.'}
        if self.bounds is None:
            self.bounds = []
            for obj in self.page.get_objects(filter=[pdfium.raw.FPDF_PAGEOBJ_IMAGE], max_depth=8):
                if len(self.bounds) >= 5000:
                    raise ValueError('Too many page images')
                self.bounds.append(obj.get_bounds())
        area = (box[2] - box[0]) * (box[3] - box[1])
        coverage = max((max(0, min(box[2], b[2]) - max(box[0], b[0])) *
                        max(0, min(box[3], b[3]) - max(box[1], b[1])) / area for b in self.bounds), default=0)
        if coverage < .15:
            return {'status': 'plain', 'reason': 'A felirat nem esik fotó területére.'}
        if self.failed or self.page.get_rotation() != 0:
            return {'status': 'review', 'reason': 'A képre eső felirat háttere bizonytalan; a találatot megtartottuk.'}
        width, height = self.page.get_width(), self.page.get_height()
        if self.image is None:
            self.scale = min(1.5, math.sqrt(min(self.max_pixels, 2_000_000) / (width * height)), 4096 / max(width, height))
            bitmap = self.page.render(scale=self.scale, limit_image_cache=True)
            try:
                self.image = rgb(bitmap.to_pil()).copy()
            finally:
                bitmap.close()
        # Sample only a ring outside the glyph box. Text strokes themselves
        # must not turn a plain gray/white backing plate into a "photograph".
        s = self.scale
        page_box = self.page.get_bbox()
        x0, y0 = (box[0] - page_box[0]) * s, (page_box[3] - box[3]) * s
        x1, y1 = (box[2] - page_box[0]) * s, (page_box[3] - box[1]) * s
        margin = max(4, min(box[3] - box[1], 10)) * s
        left, top = max(0, int(x0 - margin)), max(0, int(y0 - margin))
        right, bottom = min(self.image.width, math.ceil(x1 + margin)), min(self.image.height, math.ceil(y1 + margin))
        step = max(1, math.ceil(math.sqrt(max(0, (right - left) * (bottom - top)) / 2500)))
        bands = [[], [], [], []]
        for y in range(top, bottom, step):
            for x in range(left, right, step):
                if x0 - 1 <= x <= x1 + 1 and y0 - 1 <= y <= y1 + 1:
                    continue
                band = 0 if y < y0 - 1 else (1 if y > y1 + 1 else (2 if x < x0 else 3))
                bands[band].append(self.image.getpixel((x, y)))
        stats = self.statistics([pixel for band in bands for pixel in band])
        if stats is None:
            return {'status': 'review', 'reason': 'Túl kevés háttérminta; a találatot megtartottuk.'}
        evidence = dict(stats, image_coverage=round(coverage, 3))
        if stats['uniform'] >= .88:
            return dict(evidence, status='plain', reason='Egyszínű, üres háttér a felirat körül.')
        textured = sum(bool(part and part['uniform'] < .7 and part['colors'] >= 6 and part['spread'] >= 35)
                       for part in (self.statistics(band) for band in bands))
        if coverage >= .9 and stats['uniform'] < .65 and stats['colors'] >= 8 and stats['spread'] >= 40 and textured >= 2:
            return dict(evidence, status='excluded', reason='Fotó területére írt felirat, több oldalon nem egyszínű képi háttérrel; kihagyva.')
        return dict(evidence, status='review', reason='A felirat részben képre vagy nem egyértelmű háttérre esik; a találatot megtartottuk.')


def locate(textpage, expression, text):
    result = []
    # A fresh search for every identical literal used to return only its first
    # occurrence. Enumerate all physical occurrences, including same-page repeats.
    for literal in dict.fromkeys(m.group().upper() for m in expression.finditer(text)):
        finder = textpage.search(literal, match_case=False, match_whole_word=True)
        try:
            while (hit := finder.get_next()) is not None:
                start, count = hit
                # PDFium's whole-word flag can accept a numeric prefix (e.g.
                # MODEL1 inside MODEL11). Recheck our exact boundary expression
                # against the physical occurrence, including adjacent chars.
                before = textpage.get_text_range(start - 1, 1) if start else ''
                actual = textpage.get_text_range(start, count)
                after = textpage.get_text_range(start + count, 1) if start + count < textpage.count_chars() else ''
                accepted = expression.match(before + actual + after, len(before))
                if not accepted or accepted.end() != len(before) + len(actual):
                    continue
                boxes = [textpage.get_charbox(start), textpage.get_charbox(start + count - 1)]
                box = [min(b[0] for b in boxes), min(b[1] for b in boxes),
                       max(b[2] for b in boxes), max(b[3] for b in boxes)]
                if box not in result:
                    result.append(box)
        finally:
            finder.close()
    return result


def toc_entries(text, pdf_page):
    """Literal printed start pages. Never infer an offset from the TOC itself."""
    section, entries = None, []
    sections = {"MEN", "WOMEN", "JUNIOR", "JUNIORS", "ACCESSORIES", "ACCESORIES", "SHOES"}
    for line in text.splitlines():
        line = re.sub(r"\s+", " ", line).strip().upper().replace("’", "'")
        if line in sections:
            section = line
            continue
        match = re.fullmatch(r"(\d{1,4})\s+([A-Z][A-Z ,&/'\-]+)", line)
        if not section or not match:
            continue
        start, title = int(match[1]), match[2].strip()
        terminal = title in {"INDEX", "SIZE CHART", "SIZE CHARTS"}
        if section in {"MEN", "WOMEN"}:
            name = section + "'S " + title
        elif section == "SHOES" and title in {"MEN", "WOMEN"}:
            name = title + "'S SHOES"
        else:
            name = title
        entries.append({"start": start, "name": None if terminal else name,
                        "section": section, "title": title, "toc_pdf_page": pdf_page})
    # A product page with a category heading is not a table of contents.
    return entries if len(entries) >= 3 else []


def printed_footer(textpage, text, height):
    candidates = []
    for literal in dict.fromkeys(re.findall(r"(?<!\w)\d{1,4}(?!\w)", text)):
        for box in locate(textpage, re.compile(r"(?<!\w)" + re.escape(literal) + r"(?!\w)"), literal):
            if box[1] >= 0 and box[3] < height * .065:
                candidate = {"number": int(literal), "box": box}
                if candidate not in candidates:
                    candidates.append(candidate)
    values = {candidate["number"] for candidate in candidates}
    return {"number": next(iter(values)) if len(values) == 1 else None, "candidates": candidates}


def product_badges(textpage, text, page_hits, width, height):
    """Associate vertical/horizontal badges to model anchors, not extraction order."""
    anchors = list(page_hits)
    # Unknown/other-season and excluded photo captions must still claim their
    # nearby badges. They do not become proposals or donate badges to a match.
    for code in dict.fromkeys(re.findall(r"\b[A-Z]\d{2}[\s-]*\d{3}[WS]\d{2}\b", text, re.I)):
        for box in locate(textpage, pattern(code), text):
            if not any(anchor['box'] == box for anchor in anchors):
                anchors.append({'box': box})
    assignments = {id(hit): [] for hit in anchors}
    ambiguous = set()
    badges = []
    for label in ("ACTIVE", "CASUAL"):
        # ACTIVE WEAR is a category, not an exclusivity label.
        expression = re.compile(r"\b" + label + (r"\b(?!\s+WEAR\b)" if label == "ACTIVE" else r"\b"), re.I)
        literals = list(expression.finditer(text))
        if not literals:
            continue
        # locate() searches every occurrence; discard ACTIVE WEAR boxes separately.
        excluded = locate(textpage, re.compile(r"\bACTIVE\s+WEAR\b", re.I), text) if label == "ACTIVE" else []
        for box in locate(textpage, re.compile(r"\b" + label + r"\b", re.I), text):
            if any(e[0] - 2 <= center(box)[0] <= e[2] + 2 and e[1] - 2 <= center(box)[1] <= e[3] + 2 for e in excluded):
                continue
            # Only a standalone badge, not e.g. "CASUAL & SPORTY MAIN UPPER
            # SHAPE" in a product description. Inspect physical neighbouring
            # text, since extraction order puts rotated badges at page end.
            vertical = box[3] - box[1] > box[2] - box[0]
            margin = min(box[2] - box[0], box[3] - box[1]) * 2.5
            adjacent = textpage.get_text_bounded(max(0, box[0] - (1 if vertical else margin)),
                max(0, box[1] - (margin if vertical else 1)),
                min(width, box[2] + (1 if vertical else margin)),
                min(height, box[3] + (margin if vertical else 1)))
            if re.sub(r"\s+", "", adjacent).upper() != label:
                continue
            badges.append({"label": label, "box": box})
    for badge in badges:
        bx, by = center(badge["box"])
        # Codes sit at the top of a product block; a vertical badge's centre may
        # be below it. A badge must stay within its nearest product row/column.
        ranked = sorted(anchors, key=lambda hit: abs(center(hit["box"])[1] - by) * 3 + abs(center(hit["box"])[0] - bx) * .15)
        if not ranked:
            continue
        nearest = ranked[0]
        vertical = abs(center(nearest["box"])[1] - by)
        if vertical > height * .13:
            continue
        cost = lambda hit: abs(center(hit["box"])[1] - by) * 3 + abs(center(hit["box"])[0] - bx) * .15
        if len(ranked) > 1 and cost(ranked[1]) - cost(nearest) < 12:
            ambiguous.update(id(h) for h in ranked[:2])
        else:
            assignments[id(nearest)].append(badge)
    for hit in page_hits:
        found = assignments[id(hit)]
        labels = {badge["label"] for badge in found}
        uncertain = id(hit) in ambiguous or len(labels) > 1
        hit["exclusivity"] = {"status": "ambiguous" if uncertain else ("recognized" if labels else "empty"),
                              "value": {"ACTIVE": "Normál AH", "CASUAL": "Normál TC"}.get(next(iter(labels), "")) if not uncertain else None,
                              "badges": found}


def enrich_metadata(results, contents, page_offset, warnings_out):
    # Conflicting/repeated contents are never resolved by choosing the first one.
    by_start = {}
    for entry in contents:
        by_start.setdefault(entry["start"], []).append(entry)
    entries = []
    rank = 0
    for start in sorted(by_start):
        candidates = by_start[start]
        names = {candidate["name"] for candidate in candidates}
        if len(names) == 1 and candidates[0]["name"] is not None:
            rank += 10
        entries.append(dict(candidates[0], sort=rank, ambiguous=len(names) != 1))
    if not entries:
        warnings_out.append("Nincs felismerhető tartalomjegyzék; a katalóguscsoportot kézzel kell ellenőrizni/megadni.")
    for row in results:
        if not row["hits"]:
            continue
        first = row["hits"][0]
        footer = first["footer"]
        printed = footer["number"]
        source = "footer" if printed is not None else "configured_offset"
        logical = printed if printed is not None else first["page"] - page_offset
        issues = []
        if first.get('background', {}).get('status') == 'review':
            issues.append(first['background']['reason'])
        if printed is None:
            issues.append("A nyomtatott oldalszám nem olvasható egyértelműen; a beállított oldaleltolásból származó érték ellenőrizendő.")
        conflict = printed is not None and printed + page_offset != first["page"]
        if conflict:
            issues.append("A nyomtatott oldalszám és a katalógus oldaleltolása eltér. Javítsa a katalógus oldaleltolását és készítsen új munkamenetet.")
        eligible = [entry for entry in entries if entry["start"] <= logical]
        group = eligible[-1] if eligible else None
        if not group or group["ambiguous"] or group["name"] is None:
            issues.append("Nincs egyértelmű tartalomjegyzék szerinti katalóguscsoport; a meglévő besorolás megmarad.")
            group = None
        badge = first["exclusivity"]
        if badge["status"] == "ambiguous":
            issues.append("Az ACTIVE/CASUAL jelölés nem rendelhető egyértelműen a modellhez; a meglévő exkluzivitás megmarad.")
        row["metadata"] = {"catalog_page": logical, "page_source": source, "footer": footer,
                           "page_mapping_conflict": conflict, "group": group,
                           "exclusivity": badge, "issues": issues}
    return entries


def rgb(image):
    image = ImageOps.exif_transpose(image)
    if image.mode in ("RGBA", "LA") or "transparency" in image.info:
        rgba = image.convert("RGBA")
        background = Image.new("RGBA", rgba.size, "white")
        background.alpha_composite(rgba)
        image = background
    return image.convert("RGB")


def signature(image):
    image = rgb(image)
    image.thumbnail((512, 512))
    # Ignore the white surround common to catalogue and studio product photos.
    mask = ImageChops.difference(image, Image.new("RGB", image.size, "white")).convert("L")
    bounds = mask.point(lambda p: 255 if p > 24 else 0).getbbox()
    if bounds:
        image = image.crop(bounds)
    gray = image.convert("L").resize((17, 16))
    pixels = list(gray.get_flattened_data() if hasattr(gray, "get_flattened_data") else gray.getdata())
    bits = [pixels[y * 17 + x] > pixels[y * 17 + x + 1] for y in range(16) for x in range(16)]
    thumb = ImageOps.fit(image, (24, 24))
    return bits, list(thumb.get_flattened_data() if hasattr(thumb, "get_flattened_data") else thumb.getdata())


def similarity(a, b):
    structural = sum(x != y for x, y in zip(a[0], b[0])) / len(a[0])
    color = sum(abs(x - y) for p, q in zip(a[1], b[1]) for x, y in zip(p, q)) / (len(a[1]) * 3 * 255)
    return round(max(0, 100 * (1 - .55 * structural - .45 * color)), 2)


def render_page(page, path, dpi, max_pixels):
    scale = dpi / 72
    if page.get_width() * page.get_height() * scale * scale > max_pixels:
        raise ValueError("Az oldal a megengedett képméretnél nagyobb. Válasszon kisebb DPI-t.")
    bitmap = page.render(scale=scale)
    try:
        image = rgb(bitmap.to_pil())
        image.save(path, "JPEG", quality=94, dpi=(dpi, dpi), subsampling=0)
    finally:
        bitmap.close()


def check_output(directory, request):
    if sum(p.stat().st_size for p in directory.iterdir() if p.is_file()) > request.get('max_output_bytes', 536_870_912):
        raise ValueError('A feldolgozási kimenet túl nagy.')
    if shutil.disk_usage(directory).free < 128 * 1024 * 1024:
        raise ValueError('Nincs elegendő szabad lemezterület.')


def process(request):
    with pdfium.PdfDocument(request["pdf"]) as doc:
        return process_document(request, doc)


def process_document(request, doc):
    operation = request["operation"]
    destination = Path(request["output"])
    destination.mkdir(parents=True, exist_ok=True)
    if not 0 < len(doc) <= request["max_pages"]:
        raise ValueError("A PDF oldalszáma meghaladja a megengedett korlátot.")
    products = request.get("products", [])
    expressions = {p["id"]: pattern(p["model_code"]) for p in products if normalized(p["model_code"])}
    hits, catalog_images, pages, contents = [], [], [], []
    excluded_hits, background_review_hits = [], []
    text_characters = 0
    warnings_out = []
    for index in range(len(doc)):
        check_output(destination, request)
        page = doc[index]
        try:
            number = index + 1
            if operation == "pages":
                name = f"page-{number:03d}.jpg"
                render_page(page, destination / name, request["dpi"], request["max_pixels"])
                pages.append({"page": number, "file": name})
                continue
            textpage = page.get_textpage()
            background = ModelBackground(page, request['max_pixels'])
            try:
                text = textpage.get_text_range()
                text_characters += len(text.strip())
                page_hits = []
                for product in products:
                    if product['id'] not in expressions:
                        continue
                    for box in locate(textpage, expressions[product["id"]], text):
                        hit = {"product_id": product["id"], "model_code": product["model_code"],
                               "page": number, "box": box}
                        hit['background'] = background.classify(box)
                        if hit['background']['status'] in {'excluded', 'review'}:
                            audit = dict(hit, model_name=product.get('name', ''))
                            (excluded_hits if hit['background']['status'] == 'excluded' else background_review_hits).append(audit)
                            if len(excluded_hits) + len(background_review_hits) > 10000:
                                raise ValueError('Túl sok ellenőrizendő modellfelirat.')
                        if hit['background']['status'] == 'excluded':
                            continue
                        page_hits.append(hit)
                # Reading order by horizontal rows, then left to right. Always reviewable.
                page_hits.sort(key=lambda h: (-round(h["box"][3] / 24), h["box"][0]))
                if operation == "metadata":
                    contents.extend(toc_entries(text, number))
                    footer = printed_footer(textpage, text, page.get_height()) if page_hits else None
                    product_badges(textpage, text, page_hits, page.get_width(), page.get_height())
                    for hit in page_hits:
                        hit["footer"] = footer
                hits.extend(page_hits)
                if operation != "photos":
                    continue
                color_labels = []
                for product in products:
                    if not any(h["product_id"] == product["id"] for h in page_hits):
                        continue
                    for color in product["colors"]:
                        if not normalized(color['name']):
                            continue
                        for box in locate(textpage, pattern(color["name"]), text):
                            if standalone_color_label(textpage, box, color['name']):
                                color_labels.append({"product_id": product["id"], "color_id": color["id"], "box": box})
                for ordinal, obj in enumerate(page.get_objects(filter=[pdfium.raw.FPDF_PAGEOBJ_IMAGE], max_depth=8)):
                    if len(catalog_images) >= 5000:
                        raise ValueError("Túl sok beágyazott kép a PDF-ben.")
                    box = obj.get_bounds()
                    if abs((box[2] - box[0]) * (box[3] - box[1])) < 200:
                        continue
                    closest_models = sorted(page_hits, key=lambda h: distance(box, h["box"]))
                    if not closest_models:
                        continue
                    model = closest_models[0]
                    color_match = color_below_image(box, [c for c in color_labels if c['product_id'] == model['product_id']])
                    try:
                        width, height = obj.get_px_size()
                        if width * height > request["max_pixels"]:
                            raise ValueError("Túl nagy beágyazott kép.")
                        # Explicitly detach all pixels before freeing PDFium's foreign buffer.
                        bitmap = obj.get_bitmap(render=True)
                        try:
                            image = bitmap.to_pil().copy()
                        finally:
                            bitmap.warn_on_close = False  # Safe: the Pillow copy owns its pixels.
                            bitmap.close()
                        image = rgb(image)
                        file = f"embedded-{number:03d}-{ordinal:04d}.jpg"
                        image.thumbnail((800, 800))
                        image.save(destination / file, "JPEG", quality=90)
                        catalog_images.append({"product_id": model["product_id"],
                                               "color_id": color_match['color_id'], 'color_evidence': color_match,
                                               "page": number, "file": file, "signature": signature(image)})
                    except Exception:
                        warnings_out.append(f"Nem kinyerhető kép: {number}. oldal / {ordinal + 1}.")
            finally:
                background.close()
                textpage.close()
        finally:
            page.close()
    if operation == "pages":
        return {"pages": pages, "page_count": len(doc), "warnings": []}
    # Leave room for manual insertion; repeated mentions do not consume ranks.
    ranks = {product_id: (i + 1) * 10 for i, product_id in
             enumerate(dict.fromkeys(h['product_id'] for h in hits))}
    results = []
    for position, product in enumerate(products):
        found = [h for h in hits if h["product_id"] == product["id"]]
        first = found[0] if found else None
        results.append({"product_id": product["id"], "hits": found,
                        "page": first["page"] if first else None,
                        "sort": ranks.get(product['id'])})
    groups = {}
    for product in products:
        key = normalized(product['model_code'])
        if key:
            groups.setdefault(key, []).append(product)
    duplicates = []
    for key, models in groups.items():
        found = [h for h in hits if h['product_id'] in {p['id'] for p in models}]
        physical = {(h['page'], tuple(h['box'])): {'page': h['page'], 'box': h['box']} for h in found}
        if len(physical) > 1 or len(models) > 1:
            duplicates.append({'model_code': key, 'product_ids': [p['id'] for p in models],
                               'names': [p.get('name', p['model_code']) for p in models],
                               'occurrences': len(physical), 'hits': list(physical.values())})
            warnings_out.append(f"Ismétlődő/ütköző modellkód: {key}; PDF-oldalak: " +
                                ', '.join(str(n) for n in sorted({h['page'] for h in found})) +
                                f"; előfordulás: {len(physical)}. Ellenőrizze, nem több modell kapta-e ugyanazt a kódot.")
    if operation in ("metadata", "validation"):
        if not hits:
            warnings_out.append("Csak fotóra írt modellkódokat találtunk; ezeket kihagytuk. Ellenőrizze a kihagyott feliratok listáját."
                                if excluded_hits else "A PDF-ben nem találtunk törzsbeli modellkódot. Ha a lapok képként vannak elmentve, szöveget megőrző PDF szükséges; OCR-felismerést nem végzünk.")
        contents = enrich_metadata(results, contents, int(request.get('page_offset', 0)), warnings_out) if operation == 'metadata' else []
        return {"products": results, "duplicates": duplicates, "page_count": len(doc), "warnings": warnings_out,
                "excluded_hits": excluded_hits, "background_review_hits": background_review_hits,
                "text_characters": text_characters, "matched_models": sum(bool(row['hits']) for row in results), "contents": contents}
    photos = []
    for source in request.get("images", []):
        check_output(destination, request)
        with Image.open(source["path"]) as image:
            photo_signature = signature(image)
            publish_file = f"photo-{source['key']}.jpg"
            rgb(image).save(destination / publish_file, "JPEG", quality=95, subsampling=0)
            preview_file = f"preview-{source['key']}.jpg"
            preview = rgb(image)
            preview.thumbnail((320, 320))
            preview.save(destination / preview_file, "JPEG", quality=85)
        candidates = []
        for target in catalog_images:
            score = similarity(photo_signature, target["signature"])
            candidates.append({k: v for k, v in target.items() if k != "signature"} | {"score": score})
        candidates.sort(key=lambda c: c["score"], reverse=True)
        for candidate in candidates:
            product = next(p for p in products if p['id'] == candidate['product_id'])
            color = next((c for c in product['colors'] if c['id'] == candidate['color_id']), None)
            candidate['label'] = product['model_code'] + ' / ' + (color['name'] if color else '?')
        identity = filename_identity(source['name'], products)
        color_targets = identity.pop('color_targets', [])
        if identity['model_identified']:
            candidates = [c for c in candidates if c['product_id'] == identity['product_id']]
        if identity['color_identified']:
            if color_targets:
                targets = {(t['product_id'], t['color_id']) for t in color_targets}
                candidates = [c for c in candidates if (c['product_id'], c['color_id']) in targets]
            else:
                candidates = [c for c in candidates if c['color_id'] == identity['color_id']]
        best = dict(candidates[0]) if candidates else {}
        if identity['model_identified']:
            best['product_id'] = identity['product_id']
            # A filename-only model is certain, but the colour still needs human review.
            best['color_id'] = identity['color_id'] if identity['color_identified'] else None
            best['score'] = 100 if identity['color_identified'] else None
        elif identity['color_identified']:
            identity['color_id'] = best.get('color_id')
        method = ('filename' if identity['model_identified'] and identity['color_identified'] else
                  'filename_model' if identity['model_identified'] else
                  'filename_color' if identity['color_identified'] else 'visual_review')
        photos.append({"source": source["key"], "publish_file": publish_file, "preview_file": preview_file, "best": best, "candidates": candidates[:3],
                       "method": method, 'identity': identity})
    context_pages = []
    product_pages = []
    for product, result in zip(products, results):
        page = result['page'] or ((product.get('catalog_page') or 0) + int(request.get('page_offset', 0))
                                  if product.get('catalog_page') else None)
        if page and 1 <= page <= len(doc):
            product_pages.append({'product_id': product['id'], 'page': page})
    for number in sorted({p['page'] for p in product_pages}):
        check_output(destination, request)
        name = f'context-page-{number:03d}.jpg'
        page = doc[number - 1]
        try:
            render_page(page, destination / name, 120, request['max_pixels'])
        finally:
            page.close()
        context_pages.append({'page': number, 'file': name})
    check_output(destination, request)
    return {"photos": photos, "products": results, "duplicates": duplicates, "page_count": len(doc), "warnings": warnings_out,
            'context_pages': context_pages, 'product_pages': product_pages,
            "excluded_hits": excluded_hits, "background_review_hits": background_review_hits}


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument("--request")
    parser.add_argument("--result")
    parser.add_argument("--check", action="store_true")
    parser.add_argument("--self-test", action="store_true")
    args = parser.parse_args()
    if args.self_test:
        # Minimal digital PDF; no ReportLab, network or business data is involved.
        text = b'BT /F1 12 Tf 50 700 Td (PROBE123 BLACK) Tj ET'
        objects = [b'<< /Type /Catalog /Pages 2 0 R >>', b'<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
                   b'<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /Font << /F1 4 0 R >> >> /Contents 5 0 R >>',
                   b'<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>', b'<< /Length '+str(len(text)).encode()+b' >>\nstream\n'+text+b'\nendstream']
        pdf = b'%PDF-1.4\n'
        offsets = []
        for index, obj in enumerate(objects, 1):
            offsets.append(len(pdf)); pdf += str(index).encode()+b' 0 obj\n'+obj+b'\nendobj\n'
        xref = len(pdf)
        pdf += b'xref\n0 6\n0000000000 65535 f \n'+b''.join(('%010d 00000 n \n'%n).encode() for n in offsets)
        pdf += b'trailer\n<< /Size 6 /Root 1 0 R >>\nstartxref\n'+str(xref).encode()+b'\n%%EOF\n'
        with tempfile.TemporaryDirectory() as temporary:
            source = Path(temporary)/'probe.pdf'; source.write_bytes(pdf)
            request = {'pdf':str(source),'output':temporary,'operation':'metadata','max_pages':1,'max_pixels':40000000,
                       'products':[{'id':1,'model_code':'PROBE123','colors':[]}], 'dpi':150}
            data = process(request)
            assert data['products'][0]['page'] == 1
            request['operation'] = 'pages'
            assert len(process(request)['pages']) == 1
        print(json.dumps({'ok':True,'pypdfium2':importlib.metadata.version('pypdfium2'),'Pillow':importlib.metadata.version('Pillow')}))
        return
    if args.check:
        print(json.dumps({'ok': True, 'pypdfium2': importlib.metadata.version('pypdfium2'), 'Pillow': importlib.metadata.version('Pillow')}))
        return
    if not args.request or not args.result:
        parser.error('--request and --result are required')
    try:
        # Unix workers also cap the child process address space and CPU time.
        try:
            import resource
            resource.setrlimit(resource.RLIMIT_AS, (2_147_483_648, 2_147_483_648))
            resource.setrlimit(resource.RLIMIT_CPU, (900, 900))
        except ImportError:
            pass  # Windows: the supervising Laravel process enforces the timeout.
        result = process(json.loads(Path(args.request).read_text(encoding="utf-8")))
        Path(args.result).write_text(json.dumps(result, ensure_ascii=False), encoding="utf-8")
    except Exception as exc:
        # Paths, environment and credentials are deliberately not included.
        print(json.dumps({"error": type(exc).__name__, "message": "PDF/képfeldolgozási hiba. Ellenőrizze a fájlokat és a feldolgozó környezetet."}))
        raise SystemExit(1)


if __name__ == "__main__":
    main()
