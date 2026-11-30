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
    return re.compile(r"(?<![A-Z0-9])" + r"[\s_\-]*".join(re.escape(c) for c in chars) + r"(?![A-Z0-9])", re.I)


def center(box):
    return ((box[0] + box[2]) / 2, (box[1] + box[3]) / 2)


def distance(first, second):
    a, b = center(first), center(second)
    return math.hypot(a[0] - b[0], a[1] - b[1])


def locate(textpage, expression, text):
    result = []
    # A fresh search for every identical literal used to return only its first
    # occurrence. Enumerate all physical occurrences, including same-page repeats.
    for literal in dict.fromkeys(m.group().upper() for m in expression.finditer(text)):
        finder = textpage.search(literal, match_case=False, match_whole_word=True)
        try:
            while (hit := finder.get_next()) is not None:
                start, count = hit
                boxes = [textpage.get_charbox(start), textpage.get_charbox(start + count - 1)]
                box = [min(b[0] for b in boxes), min(b[1] for b in boxes),
                       max(b[2] for b in boxes), max(b[3] for b in boxes)]
                if box not in result:
                    result.append(box)
        finally:
            finder.close()
    return result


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
    hits, catalog_images, pages = [], [], []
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
            try:
                text = textpage.get_text_range()
                page_hits = []
                for product in products:
                    if product['id'] not in expressions:
                        continue
                    for box in locate(textpage, expressions[product["id"]], text):
                        hit = {"product_id": product["id"], "model_code": product["model_code"],
                               "page": number, "box": box}
                        page_hits.append(hit)
                # Reading order by horizontal rows, then left to right. Always reviewable.
                page_hits.sort(key=lambda h: (-round(h["box"][3] / 24), h["box"][0]))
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
                    labels = sorted([c for c in color_labels if c["product_id"] == model["product_id"]],
                                    key=lambda c: distance(box, c["box"]))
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
                                               "color_id": labels[0]["color_id"] if labels else None,
                                               "page": number, "file": file, "signature": signature(image)})
                    except Exception:
                        warnings_out.append(f"Nem kinyerhető kép: {number}. oldal / {ordinal + 1}.")
            finally:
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
        return {"products": results, "duplicates": duplicates, "page_count": len(doc), "warnings": warnings_out}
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
        # Exact structured filename is stronger evidence than visual similarity.
        stem = normalized(Path(source["name"]).stem)
        exact = []
        for product in products:
            for color in product["colors"]:
                prefix = normalized(product["model_code"] + color["name"])
                if stem == prefix or (stem.startswith(prefix) and stem[len(prefix):].isdigit()):
                    exact.append({"product_id": product["id"], "color_id": color["id"], "score": 100, "method": "filename"})
        best = exact[0] if len(exact) == 1 else (candidates[0] if candidates else {})
        if len(exact) == 1:
            candidates = [c for c in candidates if c['product_id'] == best['product_id'] and c['color_id'] == best['color_id']]
        photos.append({"source": source["key"], "publish_file": publish_file, "preview_file": preview_file, "best": best, "candidates": candidates[:3],
                       "method": "filename" if len(exact) == 1 else "visual_review"})
    return {"photos": photos, "products": results, "duplicates": duplicates, "page_count": len(doc), "warnings": warnings_out}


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
