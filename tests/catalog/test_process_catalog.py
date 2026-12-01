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

    def test_toc_sections_keep_literal_printed_page_ranges_and_ten_step_group_order(self):
        toc = ("MEN\n1 LONG TROUSERS\n3 DENIM\nWOMEN\n5 DENIM\nJUNIOR\n7 BOY\n"
               "ACCESSORIES\n9 CAPS\nSHOES\n11 MEN\n13 WOMEN\n15 INDEX\n16 SIZE CHARTS")
        pdf = canvas.Canvas(str(self.root / 'toc.pdf'), pagesize=(595, 842))
        text = pdf.beginText(40, 790)
        text.textLines(toc)
        pdf.drawText(text)
        pdf.showPage()
        pdf.showPage()  # two physical pages precede printed page 1
        for number in range(1, 17):
            pdf.drawString(300, 760, f'MODEL{number}')
            pdf.drawString(40, 25, f'{number} |')
            pdf.showPage()
        pdf.save()
        self.request.update(pdf=str(self.root / 'toc.pdf'), max_pages=30, page_offset=2,
                            products=[{'id':i, 'model_code':f'MODEL{i}', 'colors':[]} for i in range(1, 17)])
        result = worker.process(self.request)
        expected = ["MEN'S LONG TROUSERS", "MEN'S LONG TROUSERS", "MEN'S DENIM", "MEN'S DENIM",
                    "WOMEN'S DENIM", "WOMEN'S DENIM", 'BOY', 'BOY', 'CAPS', 'CAPS',
                    "MEN'S SHOES", "MEN'S SHOES", "WOMEN'S SHOES", "WOMEN'S SHOES", None, None]
        self.assertEqual(expected, [(row['metadata']['group'] or {}).get('name') for row in result['products']])
        self.assertEqual([10, 20, 30, 40, 50, 60, 70], [entry['sort'] for entry in result['contents'] if entry['name']])
        first = result['products'][0]
        self.assertEqual(3, first['page'])
        self.assertEqual(1, first['metadata']['catalog_page'])
        self.assertEqual('footer', first['metadata']['page_source'])
        self.assertFalse(first['metadata']['page_mapping_conflict'])
        self.assertEqual([], first['metadata']['issues'])

    def test_badges_use_geometry_allow_mixed_rows_and_do_not_use_active_wear(self):
        pdf = canvas.Canvas(str(self.root / 'badges.pdf'), pagesize=(595, 842))
        pdf.drawString(30, 810, 'ACTIVE WEAR')
        pdf.drawString(300, 760, 'B10024W27')
        pdf.saveState()
        pdf.translate(30, 735)
        pdf.rotate(90)
        pdf.drawString(0, 0, 'CASUAL')
        pdf.restoreState()
        pdf.drawString(300, 520, 'B03028W27')
        pdf.drawString(30, 510, 'ACTIVE')
        pdf.drawString(300, 280, 'MISSING')
        pdf.drawString(40, 25, '1 |')
        pdf.save()
        self.request.update(pdf=str(self.root / 'badges.pdf'))
        rows = worker.process(self.request)['products']
        self.assertEqual(['Normál TC', 'Normál AH', None], [row['metadata']['exclusivity']['value'] for row in rows])
        self.assertEqual(['recognized', 'recognized', 'empty'], [row['metadata']['exclusivity']['status'] for row in rows])

    def test_an_unknown_models_badge_is_not_given_to_a_known_model(self):
        pdf = canvas.Canvas(str(self.root / 'unknown.pdf'), pagesize=(595, 842))
        pdf.drawString(300, 760, 'B10024W27')
        pdf.drawString(300, 650, 'T41-999S27')
        pdf.drawString(30, 630, 'CASUAL')
        pdf.save()
        self.request['pdf'] = str(self.root / 'unknown.pdf')
        self.assertEqual('empty', worker.process(self.request)['products'][0]['metadata']['exclusivity']['status'])

    def test_description_words_are_not_badges_and_codes_cannot_span_distant_rows(self):
        pdf = canvas.Canvas(str(self.root / 'prose.pdf'), pagesize=(595, 842))
        pdf.drawString(300, 760, 'B10024W27')
        pdf.drawString(300, 730, 'CASUAL & SPORTY MAIN UPPER SHAPE')
        pdf.drawString(300, 520, 'B03028W27')
        pdf.drawString(300, 490, 'ACTIVE LIFESTYLE PRODUCT')
        pdf.save()
        self.request['pdf'] = str(self.root / 'prose.pdf')
        self.assertEqual(['empty', 'empty'], [row['metadata']['exclusivity']['status']
                         for row in worker.process(self.request)['products'][:2]])
        self.assertIsNone(worker.pattern('MODEL11').search('MODEL1\r\n1 |'))

    def test_conflicting_badges_are_not_silently_chosen(self):
        pdf = canvas.Canvas(str(self.root / 'conflict.pdf'), pagesize=(595, 842))
        pdf.drawString(300, 760, 'B10024W27')
        pdf.drawString(30, 755, 'CASUAL')
        pdf.drawString(30, 735, 'ACTIVE')
        pdf.save()
        self.request['pdf'] = str(self.root / 'conflict.pdf')
        metadata = worker.process(self.request)['products'][0]['metadata']
        self.assertEqual('ambiguous', metadata['exclusivity']['status'])
        self.assertIsNone(metadata['exclusivity']['value'])
        self.assertTrue(metadata['issues'])

    def test_wrong_toc_page_is_not_reinterpreted_as_pdf_page(self):
        # A known bad source TOC: physically page 10, but printed page 8. The
        # literal TOC says trousers start at 10: do not automatically shift it.
        rows = [{'hits':[{'page':10, 'footer':{'number':8, 'candidates':[]},
                           'exclusivity':{'status':'empty','value':None,'badges':[]}}]}]
        contents = worker.toc_entries('MEN\n8 OUTERWEAR\n10 LONG TROUSERS\n12 DENIM', 3)
        worker.enrich_metadata(rows, contents, 2, [])
        self.assertEqual("MEN'S OUTERWEAR", rows[0]['metadata']['group']['name'])
        self.assertEqual(8, rows[0]['metadata']['catalog_page'])
        worker.enrich_metadata(rows, contents, 0, [])
        self.assertTrue(rows[0]['metadata']['page_mapping_conflict'])

    def test_conflicting_toc_starts_and_missing_footer_require_review(self):
        self.request['page_offset'] = 0
        row = worker.process(self.request)['products'][0]
        self.assertEqual('configured_offset', row['metadata']['page_source'])
        self.assertTrue(row['metadata']['issues'])
        contents = worker.toc_entries('MEN\n1 OUTERWEAR\n1 DENIM\n3 SHIRTS', 1)
        worker.enrich_metadata([row], contents, 0, [])
        self.assertIsNone(row['metadata']['group'])

    def test_image_only_pdf_does_not_report_a_clean_model_validation(self):
        pdf = canvas.Canvas(str(self.root / 'raster.pdf'), pagesize=(595, 842))
        pdf.drawImage(str(self.root / 'DSC01.jpg'), 40, 200)
        pdf.save()
        self.request.update(pdf=str(self.root / 'raster.pdf'), operation='validation')
        result = worker.process(self.request)
        self.assertEqual(0, result['matched_models'])
        self.assertEqual(0, result['text_characters'])
        self.assertIn('szöveget megőrző PDF', result['warnings'][0])


if __name__ == "__main__":
    unittest.main()
