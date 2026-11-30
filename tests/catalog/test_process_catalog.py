"""Run with the catalogue worker's Python: python -m unittest discover -s tests/catalog."""
import importlib.util
import tempfile
import unittest
from pathlib import Path

from PIL import Image, ImageDraw
from reportlab.pdfgen import canvas

spec = importlib.util.spec_from_file_location("catalog_worker", Path(__file__).resolve().parents[2] / "infrastructure/catalog/process_catalog.py")
worker = importlib.util.module_from_spec(spec)
spec.loader.exec_module(worker)


class CatalogWorkerTest(unittest.TestCase):
    def setUp(self):
        self.temporary = tempfile.TemporaryDirectory()
        self.root = Path(self.temporary.name)
        image = Image.new("RGB", (200, 200), "white")
        draw = ImageDraw.Draw(image)
        draw.rectangle((50, 50, 150, 160), fill="navy")
        draw.arc((65, 10, 135, 100), 180, 360, fill="black", width=8)
        image.save(self.root / "DSC01.jpg")
        pdf = canvas.Canvas(str(self.root / "catalog.pdf"), pagesize=(595, 842))
        pdf.drawString(50, 790, "B10-024W27 EMIRO")
        pdf.drawImage(str(self.root / "DSC01.jpg"), 50, 520, width=180, height=180)
        pdf.drawString(80, 510, "BLACK")
        pdf.drawString(320, 790, "B03028W27 OTHER")
        pdf.showPage()
        pdf.drawString(50, 790, "Second page")
        pdf.save()
        self.request = {"operation": "metadata", "pdf": str(self.root / "catalog.pdf"),
                        "output": str(self.root / "output"), "dpi": 150, "max_pages": 10,
                        "max_pixels": 40_000_000,
                        "products": [{"id": 1, "model_code": "B10024W27", "colors": [{"id": 3, "name": "BLACK"}]},
                                     {"id": 2, "model_code": "B03028W27", "colors": []},
                                     {"id": 9, "model_code": "MISSING", "colors": []}],
                        "images": [{"key": "abc", "name": "DSC01.jpg", "path": str(self.root / "DSC01.jpg")}]}

    def tearDown(self):
        self.temporary.cleanup()

    def test_metadata_normalizes_hyphens_preserves_order_and_reports_missing(self):
        result = worker.process(self.request)
        self.assertEqual(1, result["products"][0]["page"])
        self.assertEqual(10, result["products"][0]["sort"])
        self.assertEqual(20, result["products"][1]["sort"])
        self.assertIsNone(result["products"][2]["page"])

    def test_same_page_and_cross_page_duplicate_codes_are_all_reported(self):
        pdf = canvas.Canvas(str(self.root / "duplicates.pdf"), pagesize=(595, 842))
        pdf.drawString(50, 790, 'B10024W27 EMIRO')
        pdf.drawString(320, 790, 'B10024W27 DIFFERENT MODEL')
        pdf.drawString(50, 700, 'B03028W27 OTHER')
        pdf.drawString(50, 600, 'XB10024W27X not a match')
        pdf.showPage()
        pdf.drawString(50, 790, 'B10-024W27 REPEATED')
        pdf.save()
        self.request.update(operation='validation', pdf=str(self.root / 'duplicates.pdf'))
        result = worker.process(self.request)
        duplicate = result['duplicates'][0]
        self.assertEqual('B10024W27', duplicate['model_code'])
        self.assertEqual(3, duplicate['occurrences'])
        self.assertEqual([1, 1, 2], [h['page'] for h in duplicate['hits']])
        self.assertEqual(20, result['products'][1]['sort'])
        self.assertTrue(result['warnings'])
        self.assertEqual([], list((self.root / 'output').glob('*.jpg')))

    def test_normalized_master_code_collisions_are_not_counted_as_extra_pdf_occurrences(self):
        self.request['operation'] = 'validation'
        self.request['products'].append({'id': 20, 'model_code': 'B10-024W27', 'name': 'Other model', 'colors': []})
        duplicate = worker.process(self.request)['duplicates'][0]
        self.assertEqual([1, 20], duplicate['product_ids'])
        self.assertEqual(1, duplicate['occurrences'])

    def test_visual_matching_suggests_model_and_color_but_never_claims_certainty(self):
        self.request["operation"] = "photos"
        result = worker.process(self.request)
        photo = result["photos"][0]
        self.assertEqual("visual_review", photo["method"])
        self.assertEqual(1, photo["best"]["product_id"])
        self.assertEqual(3, photo["best"]["color_id"])
        # Page-render resampling changes pixels; identity must remain the best match.
        self.assertGreater(photo["best"]["score"], 90)
        self.assertTrue((self.root / "output" / photo["publish_file"]).is_file())

    def test_render_is_separate_and_uses_numbered_jpegs(self):
        self.request["operation"] = "pages"
        result = worker.process(self.request)
        self.assertEqual(["page-001.jpg", "page-002.jpg"], [p["file"] for p in result["pages"]])
        with Image.open(self.root / "output/page-001.jpg") as image:
            self.assertAlmostEqual(150, image.info["dpi"][0], places=0)
            self.assertGreater(image.width, 1200)

    def test_limits_and_whole_code_boundary(self):
        self.assertIsNone(worker.pattern("B10024W27").search("XB10024W27X"))
        self.request["max_pages"] = 1
        with self.assertRaises(ValueError):
            worker.process(self.request)


if __name__ == "__main__":
    unittest.main()
