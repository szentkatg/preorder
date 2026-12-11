"""Run with the catalogue worker's Python: python -m unittest discover -s tests/catalog."""
import importlib.util
import os
import shutil
import tempfile
import unittest
from unittest.mock import patch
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

    def test_pdf_color_caption_must_be_below_the_image_not_closer_above_it(self):
        image = [100, 200, 200, 400]
        labels = [{'color_id': 4, 'box': [130, 410, 170, 418]},
                  {'color_id': 3, 'box': [130, 182, 170, 190]}]
        result = worker.color_below_image(image, labels)
        self.assertEqual(3, result['color_id'])
        self.assertEqual('identified', result['status'])
        self.assertEqual(10, result['vertical_gap'])

    def test_pdf_color_caption_rejects_side_inside_and_distant_text(self):
        image = [100, 200, 200, 400]
        for box in [[220, 184, 260, 192], [130, 220, 170, 228], [130, 140, 170, 148]]:
            with self.subTest(box=box):
                result = worker.color_below_image(image, [{'color_id': 3, 'box': box}])
                self.assertIsNone(result['color_id'])
                self.assertEqual('missing', result['status'])

    def test_pdf_color_caption_uses_the_first_line_and_leaves_conflicting_colors_ambiguous(self):
        image = [100, 200, 200, 400]
        labels = [{'color_id': 3, 'box': [120, 182, 145, 190]},
                  {'color_id': 4, 'box': [155, 181, 185, 189]}]
        result = worker.color_below_image(image, labels)
        self.assertIsNone(result['color_id'])
        self.assertEqual('ambiguous', result['status'])
        self.assertEqual([3, 4], result['candidate_color_ids'])
        labels[1]['box'] = [155, 163, 185, 171]
        self.assertEqual(3, worker.color_below_image(image, labels)['color_id'])
        labels[1] = dict(labels[0], box=[155, 181, 185, 189])
        self.assertEqual(3, worker.color_below_image(image, labels)['color_id'])

    def test_nantessa_uncaptioned_model_photo_and_small_icons_are_not_given_offwhite_from_above(self):
        labels = [{'color_id': 5091, 'box': [394.886, 626.231, 432.972, 631.919]},
                  {'color_id': 5092, 'box': [402.086, 515.159, 426.333, 520.735]}]
        for image in [[41.487, 425.197, 298.669, 759.685], [401.978, 603.519, 425.232, 612.143],
                      [402.223, 715.222, 425.477, 723.847]]:
            with self.subTest(image=image):
                self.assertIsNone(worker.color_below_image(image, labels)['color_id'])
        # A crop of the black garment row has the BLACK caption underneath it.
        self.assertEqual(5092, worker.color_below_image([385, 530, 455, 625], labels)['color_id'])

    def test_pdf_photo_uses_the_caption_below_it_not_an_above_label_or_colors_paragraph(self):
        pdf = canvas.Canvas(str(self.root / 'captions.pdf'), pagesize=(595, 842))
        pdf.drawString(50, 790, 'B10024W27 EMIRO')
        pdf.drawImage(str(self.root / 'DSC01.jpg'), 50, 520, width=180, height=180)
        pdf.drawString(80, 704, 'OFFWHITE')
        pdf.drawString(80, 510, 'COLORS: OFFWHITE, BLACK')
        pdf.drawString(100, 490, 'BLACK')
        pdf.save()
        self.request.update(operation='photos', pdf=str(self.root / 'captions.pdf'))
        self.request['products'][0]['colors'].append({'id': 4, 'name': 'OFFWHITE'})
        photo = worker.process(self.request)['photos'][0]
        self.assertEqual(3, photo['best']['color_id'])
        self.assertEqual('caption_below', photo['best']['color_evidence']['source'])
        self.assertTrue(all(c['color_id'] == 3 for c in photo['candidates']))

    def test_pdf_photo_without_a_caption_below_it_has_no_guessed_color(self):
        pdf = canvas.Canvas(str(self.root / 'no-caption.pdf'), pagesize=(595, 842))
        pdf.drawString(50, 790, 'B10024W27 EMIRO')
        pdf.drawString(80, 710, 'BLACK')
        pdf.drawImage(str(self.root / 'DSC01.jpg'), 50, 520, width=180, height=180)
        pdf.save()
        self.request.update(operation='photos', pdf=str(self.root / 'no-caption.pdf'))
        photo = worker.process(self.request)['photos'][0]
        self.assertIsNone(photo['best']['color_id'])
        self.assertEqual('missing', photo['best']['color_evidence']['status'])

    def test_filename_facts_are_independent_and_accept_embedded_hyphenated_codes(self):
        products = [{'id': 1, 'model_code': 'B10-024W27', 'colors': [
            {'id': 3, 'code': '01', 'name': 'BLACK'}, {'id': 4, 'code': '02', 'name': 'NAVY'}]}]
        for name in ['shot_B10024W27_BLACK_2.jpg', 'shot_B10-024W27_BLACK.jpg',
                     'B10024W27BLACK2.jpg', 'B10-024W27_01.jpg']:
            with self.subTest(name=name):
                identity = worker.filename_identity(name, products)
                self.assertTrue(identity['model_identified'])
                self.assertTrue(identity['color_identified'])
                self.assertEqual((1, 3), (identity['product_id'], identity['color_id']))
        identity = worker.filename_identity('photo_B10024W27_front.jpg', products)
        self.assertTrue(identity['model_identified'])
        self.assertFalse(identity['color_identified'])
        self.assertIsNone(identity['color_id'])
        self.assertFalse(worker.filename_identity('XB10024W27X.jpg', products)['model_identified'])
        self.assertFalse(worker.filename_identity('B10024W270.jpg', products)['model_identified'])

    def test_underscore_fields_recognize_embedded_model_names_and_codes_without_hyphens(self):
        products = [{'id': 1, 'model_code': 'B10-024W27', 'name': 'EMIRO-W27', 'colors': [
            {'id': 3, 'code': '01', 'name': 'BLACK'}, {'id': 4, 'code': '02', 'name': 'NAVY'}]},
            {'id': 2, 'model_code': 'B03028W27', 'name': 'OTHER', 'colors': []}]
        for name in ['shot_prefixEMIRO-W27front_BLACK_1.jpg', 'shot_EMIROW27_BLACK.jpg',
                     'IMG_prefixB10-024W27front_BLACK_1.jpg', 'IMG_prefixB10024W27front_01_1.jpg']:
            with self.subTest(name=name):
                identity = worker.filename_identity(name, products)
                self.assertEqual((1, 3), (identity['product_id'], identity['color_id']))
                self.assertTrue(identity['model_identified'])
                self.assertTrue(identity['color_identified'])
        identity = worker.filename_identity('shot_EMIRO-W27_front.jpg', products)
        self.assertEqual('name', identity['model_source'])
        self.assertEqual(1, identity['product_id'])
        self.assertFalse(identity['color_identified'])
        self.assertFalse(worker.filename_identity('IMG_B10024W270_BLACK.jpg', products)['model_identified'])

    def test_filename_model_code_takes_priority_over_names_but_duplicate_names_are_ambiguous(self):
        products = [{'id': 1, 'model_code': 'B10024W27', 'name': 'EMIRO', 'colors': []},
                    {'id': 2, 'model_code': 'B03028W27', 'name': 'EMIRO', 'colors': []}]
        identity = worker.filename_identity('studio_EMIRO_front.jpg', products)
        self.assertFalse(identity['model_identified'])
        self.assertTrue(identity['issues'])
        identity = worker.filename_identity('studio_B03028W27_EMIRO_front.jpg', products)
        self.assertEqual(2, identity['product_id'])
        self.assertEqual('code', identity['model_source'])
        products[1]['name'] = None
        self.assertEqual(1, worker.filename_identity('studio_prefixEMIROfront_01.jpg', products)['product_id'])
        # A name may not be manufactured by concatenating unrelated underscore fields.
        self.assertFalse(worker.filename_identity('studio_EM_IR_O_front.jpg', products)['model_identified'])

    def test_seasonless_codes_identify_the_reported_front_and_back_files_and_colors(self):
        products = [{'id': 1594, 'model_code': 'T03125W27', 'name': 'SENFRIDO-D', 'colors': [
            {'id': 1, 'code': '01', 'name': 'BLACK'}, {'id': 2, 'code': '02', 'name': 'KHAKI'}]},
            {'id': 2, 'model_code': 'S09022W27', 'name': 'OTTAWA-D', 'colors': [{'id': 3, 'code': '01', 'name': 'KHAKI'}]}]
        for name, color in [('1_T03125_E_BLACK.jpg', 1), ('1-T03125_H_BLACK.jpg', 1),
                            ('T03125_E_KHAKI.jpg', 2), ('T03125_H_KHAKI.jpg', 2),
                            ('shot_T03-125_E_BLACK.jpg', 1), ('T03125BLACK2.jpg', 1)]:
            with self.subTest(name=name):
                identity = worker.filename_identity(name, products)
                self.assertEqual((1594, color), (identity['product_id'], identity['color_id']))
                self.assertTrue(identity['model_identified'])
                self.assertTrue(identity['color_identified'])
                self.assertEqual('code_without_season', identity['model_source'])
        identity = worker.filename_identity('T03125_E.jpg', products)
        self.assertTrue(identity['model_identified'])
        self.assertFalse(identity['color_identified'])

    def test_full_code_precedes_seasonless_code_and_seasonless_code_precedes_model_name(self):
        products = [{'id': 1, 'model_code': 'T03125W27', 'name': 'SENFRIDO-D', 'colors': []},
                    {'id': 2, 'model_code': 'S09022W27', 'name': 'OTTAWA-D', 'colors': []}]
        identity = worker.filename_identity('T03125_S09022W27_SENFRIDO-D.jpg', products)
        self.assertEqual(2, identity['product_id'])
        self.assertEqual('code', identity['model_source'])
        identity = worker.filename_identity('T03125_OTTAWA-D.jpg', products)
        self.assertEqual(1, identity['product_id'])
        self.assertEqual('code_without_season', identity['model_source'])
        products.append({'id': 3, 'model_code': 'T03125', 'colors': []})
        identity = worker.filename_identity('T03125_E.jpg', products)
        self.assertEqual(3, identity['product_id'])
        self.assertEqual('code', identity['model_source'])

    def test_colliding_seasonless_codes_stay_ambiguous_and_a_name_cannot_override_the_collision(self):
        products = [{'id': 1, 'model_code': 'T03125W27', 'name': 'SENFRIDO-D', 'colors': []},
                    {'id': 2, 'model_code': 'T03-125S27', 'name': 'OTHER', 'colors': []}]
        identity = worker.filename_identity('T03125_SENFRIDO-D_E_BLACK.jpg', products)
        self.assertFalse(identity['model_identified'])
        self.assertIsNone(identity['product_id'])
        self.assertTrue(identity['issues'])
        identity = worker.filename_identity('T03125W27_E_BLACK.jpg', products)
        self.assertEqual(1, identity['product_id'])
        # The caller supplies only this catalogue's products, not a global lookup.
        identity = worker.filename_identity('T03125_E_BLACK.jpg', products[:1])
        self.assertEqual(1, identity['product_id'])

    def test_seasonless_codes_do_not_match_longer_codes_or_explicit_other_seasons(self):
        products = [{'id': 1, 'model_code': 'T03125W27', 'colors': []}]
        for name in ['T031250_E_BLACK.jpg', 'XT03125_E_BLACK.jpg', 'T03125X_E_BLACK.jpg',
                     'T03125W26_E_BLACK.jpg', 'T03125_W26_E_BLACK.jpg', 'T03125-S27_E_BLACK.jpg']:
            with self.subTest(name=name):
                self.assertFalse(worker.filename_identity(name, products)['model_identified'])
        self.assertIsNone(worker.model_code_without_season('T0312527'))
        self.assertIsNone(worker.model_code_without_season('T1W27'))
        self.assertEqual('T03125', worker.model_code_without_season('T03-125S27'))

    def test_seasonless_code_digits_cannot_be_mistaken_for_a_color_code(self):
        products = [{'id': 1, 'model_code': 'T03125W27', 'colors': [
            {'id': 3, 'code': '01', 'name': 'BLACK'}, {'id': 4, 'code': '125', 'name': 'NAVY'}]}]
        identity = worker.filename_identity('IMG_T03_125_E_BLACK.jpg', products)
        self.assertEqual(1, identity['product_id'])
        self.assertEqual(3, identity['color_id'])
        self.assertTrue(identity['color_identified'])

    def test_seasonless_filename_overrides_a_conflicting_visual_model(self):
        self.request.update(operation='photos')
        self.request['products'][1]['colors'] = [{'id': 8, 'name': 'NAVY', 'code': '02'}]
        self.request['images'][0]['name'] = '1_B03028_H_NAVY.jpg'
        photo = worker.process(self.request)['photos'][0]
        self.assertEqual((2, 8), (photo['best']['product_id'], photo['best']['color_id']))
        self.assertEqual('filename', photo['method'])
        self.assertEqual('code_without_season', photo['identity']['model_source'])
        self.assertTrue(photo['identity']['model_identified'])
        self.assertTrue(photo['identity']['color_identified'])
        self.assertTrue(all(c['product_id'] == 2 and c['color_id'] == 8 for c in photo['candidates']))

    def test_filename_ambiguities_are_not_promoted_to_certain_identifications(self):
        products = [{'id': 1, 'model_code': 'B10024W27', 'colors': [
            {'id': 3, 'name': 'BLACK'}, {'id': 4, 'name': 'NAVY'}]},
            {'id': 2, 'model_code': 'B03028W27', 'colors': []}]
        identity = worker.filename_identity('B10024W27_BLACK_NAVY.jpg', products)
        self.assertTrue(identity['model_identified'])
        self.assertFalse(identity['color_identified'])
        self.assertTrue(identity['issues'])
        identity = worker.filename_identity('B10024W27_B03028W27.jpg', products)
        self.assertFalse(identity['model_identified'])
        self.assertTrue(identity['issues'])
        products.append(dict(products[0], id=8))
        self.assertFalse(worker.filename_identity('B10024W27_BLACK.jpg', products)['model_identified'])

    def test_filename_model_overrides_visual_guess_without_inventing_a_color(self):
        self.request.update(operation='photos')
        self.request['products'][1]['colors'] = [{'id': 8, 'name': 'NAVY', 'code': '02'}]
        self.request['images'][0]['name'] = 'shot_B03028W27_front.jpg'
        result = worker.process(self.request)
        photo = result['photos'][0]
        self.assertEqual(2, photo['best']['product_id'])
        self.assertIsNone(photo['best']['color_id'])
        self.assertEqual('filename_model', photo['method'])
        self.assertTrue(photo['identity']['model_identified'])
        self.assertTrue(all(c['product_id'] == 2 for c in photo['candidates']))
        self.assertTrue(result['context_pages'])
        self.assertTrue(all((self.root / 'output' / page['file']).is_file() for page in result['context_pages']))

    def test_full_filename_identity_wins_over_different_visual_model_and_color(self):
        self.request.update(operation='photos')
        self.request['products'][1]['colors'] = [{'id': 8, 'name': 'NAVY', 'code': '02'}]
        self.request['products'][2]['catalog_page'] = 2
        self.request['images'][0]['name'] = 'shot_B03028W27_NAVY.jpg'
        result = worker.process(self.request)
        photo = result['photos'][0]
        self.assertEqual((2, 8), (photo['best']['product_id'], photo['best']['color_id']))
        self.assertEqual('filename', photo['method'])
        self.assertTrue(photo['identity']['color_identified'])
        self.assertIn({'product_id': 9, 'page': 2}, result['product_pages'])
        self.assertTrue(all(c['product_id'] == 2 and c['color_id'] == 8 for c in photo['candidates']))

    def test_a_color_only_filename_restricts_visual_candidates_without_claiming_a_known_model(self):
        self.request.update(operation='photos')
        self.request['images'][0]['name'] = 'studio_BLACK_front.jpg'
        result = worker.process(self.request)
        photo = result['photos'][0]
        self.assertEqual('filename_color', photo['method'])
        self.assertFalse(photo['identity']['model_identified'])
        self.assertTrue(photo['identity']['color_identified'])
        self.assertEqual(3, photo['identity']['color_id'])
        self.assertEqual('BLACK', photo['identity']['color_name'])
        self.assertTrue(all(c['color_id'] == 3 for c in photo['candidates']))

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

    def background_pdf(self, backing=None, partial=False, crop=False, rotation=0):
        image = Image.new('RGB', (400, 250))
        image.putdata([(30 + (x * 7 + y * 13) % 170, 40 + (x * 3 + y * 5) % 140,
                        60 + (x * 11 + y * 3) % 130) for y in range(250) for x in range(400)])
        image.save(self.root / 'texture.png')
        target = self.root / 'background.pdf'
        pdf = canvas.Canvas(str(target), pagesize=(595, 842))
        if crop:
            pdf.setCropBox((20, 30, 575, 812))
        if rotation:
            pdf.setPageRotation(rotation)
        pdf.drawImage(str(self.root / 'texture.png'), 40, 480, width=300, height=200)
        if backing:
            pdf.setFillColorRGB(*backing)
            pdf.rect(45, 600, 260, 45, fill=1, stroke=0)
        pdf.setFillColorRGB(1, 1, 1)
        pdf.drawString(20 if partial else 60, 620, 'B10024W27 EMIRO')
        pdf.setFillColorRGB(0, 0, 0)
        pdf.drawString(50, 790, 'B10024W27 EMIRO')
        pdf.drawString(320, 790, 'B03028W27 OTHER')
        pdf.drawString(40, 25, '1 |')
        pdf.save()
        self.request['pdf'] = str(target)
        return target

    def test_photo_overlay_is_ignored_in_duplicates_ranks_and_metadata_but_audited(self):
        target = self.background_pdf()
        self.request['operation'] = 'validation'
        result = worker.process(self.request)
        self.assertEqual([], result['duplicates'])
        self.assertEqual(1, len(result['products'][0]['hits']))
        self.assertEqual([10, 20], [row['sort'] for row in result['products'][:2]])
        self.assertEqual(1, len(result['excluded_hits']))
        self.assertEqual('excluded', result['excluded_hits'][0]['background']['status'])
        self.request['operation'] = 'metadata'
        result = worker.process(self.request)
        self.assertEqual(1, result['products'][0]['metadata']['catalog_page'])
        self.assertEqual([], result['background_review_hits'])
        if os.environ.get('CATALOG_BACKGROUND_CAPTURE') == '1':
            folder = Path(__file__).resolve().parents[2] / '.tmp/catalog-background-qa'
            folder.mkdir(parents=True, exist_ok=True)
            shutil.copyfile(target, folder / 'photo-overlay.pdf')

    def test_white_gray_and_colored_plain_plates_inside_an_image_are_kept(self):
        for backing in [(1, 1, 1), (.6, .6, .6), (.1, .2, .5)]:
            with self.subTest(backing=backing):
                self.background_pdf(backing=backing)
                result = worker.process(self.request)
                self.assertEqual([], result['excluded_hits'])
                self.assertEqual([], result['background_review_hits'])
                self.assertEqual(2, len(result['products'][0]['hits']))

    def test_partial_image_overlap_is_kept_for_review_not_silently_removed(self):
        self.background_pdf(partial=True)
        result = worker.process(self.request)
        self.assertEqual([], result['excluded_hits'])
        self.assertEqual(1, len(result['background_review_hits']))
        self.assertEqual('review', result['products'][0]['hits'][1]['background']['status'])

    def test_a_photo_mention_does_not_choose_an_earlier_catalog_page(self):
        self.background_pdf()
        # Only the photo is on the first page; the real model header is on page 2.
        pdf = canvas.Canvas(str(self.root / 'early.pdf'), pagesize=(595, 842))
        pdf.drawImage(str(self.root / 'texture.png'), 40, 480, width=300, height=200)
        pdf.drawString(60, 620, 'B10024W27 EMIRO')
        pdf.drawString(40, 25, '1 |')
        pdf.showPage()
        pdf.drawString(50, 790, 'B10024W27 EMIRO')
        pdf.drawString(40, 25, '2 |')
        pdf.save()
        self.request['pdf'] = str(self.root / 'early.pdf')
        result = worker.process(self.request)
        self.assertEqual(2, result['products'][0]['page'])
        self.assertEqual(2, result['products'][0]['metadata']['catalog_page'])
        self.assertEqual(1, result['excluded_hits'][0]['page'])

    def test_only_photo_mentions_leave_the_model_missing_instead_of_proposing_a_wrong_page(self):
        self.background_pdf()
        pdf = canvas.Canvas(str(self.root / 'only-photo.pdf'), pagesize=(595, 842))
        pdf.drawImage(str(self.root / 'texture.png'), 40, 480, width=300, height=200)
        pdf.drawString(60, 620, 'B10024W27 EMIRO')
        pdf.save()
        self.request['pdf'] = str(self.root / 'only-photo.pdf')
        result = worker.process(self.request)
        self.assertIsNone(result['products'][0]['page'])
        self.assertIsNone(result['products'][0]['sort'])
        self.assertEqual([], result['products'][0]['hits'])
        self.assertEqual(1, len(result['excluded_hits']))

    def test_background_render_failure_retains_the_model_for_review(self):
        self.background_pdf()
        with patch.object(worker.pdfium.PdfPage, 'render', side_effect=RuntimeError('unsupported image')):
            result = worker.process(self.request)
        self.assertEqual([], result['excluded_hits'])
        self.assertEqual(1, len(result['background_review_hits']))
        self.assertEqual(2, len(result['products'][0]['hits']))

    def test_photo_matching_also_filters_captions_and_preserves_the_audit(self):
        self.background_pdf()
        self.request['operation'] = 'photos'
        result = worker.process(self.request)
        self.assertEqual(1, len(result['excluded_hits']))
        self.assertEqual(1, len(result['products'][0]['hits']))

    def test_ambiguous_first_hit_produces_a_review_issue_for_metadata(self):
        self.background_pdf(partial=True)
        pdf = canvas.Canvas(str(self.root / 'ambiguous-first.pdf'), pagesize=(595, 842))
        pdf.drawImage(str(self.root / 'texture.png'), 40, 480, width=300, height=200)
        pdf.drawString(20, 620, 'B10024W27 EMIRO')
        pdf.drawString(40, 25, '1 |')
        pdf.save()
        self.request['pdf'] = str(self.root / 'ambiguous-first.pdf')
        result = worker.process(self.request)
        self.assertTrue(any('megtartottuk' in issue for issue in result['products'][0]['metadata']['issues']))

    def test_an_excluded_photo_caption_cannot_donate_its_badge_to_another_model(self):
        self.background_pdf()
        pdf = canvas.Canvas(str(self.root / 'caption-badge.pdf'), pagesize=(595, 842))
        pdf.drawImage(str(self.root / 'texture.png'), 40, 480, width=300, height=200)
        pdf.drawString(60, 620, 'B10024W27 EMIRO')
        pdf.drawString(30, 610, 'CASUAL')
        pdf.drawString(360, 620, 'B03028W27 OTHER')
        pdf.drawString(40, 25, '1 |')
        pdf.save()
        self.request['pdf'] = str(self.root / 'caption-badge.pdf')
        result = worker.process(self.request)
        self.assertEqual(1, len(result['excluded_hits']))
        self.assertEqual('empty', result['products'][1]['metadata']['exclusivity']['status'])

    def test_cropped_page_origin_is_respected_when_sampling_the_background(self):
        self.background_pdf(crop=True)
        result = worker.process(self.request)
        self.assertEqual(1, len(result['excluded_hits']))
        self.assertEqual(1, len(result['products'][0]['hits']))
        self.background_pdf(crop=True, backing=(.6, .6, .6))
        self.assertEqual([], worker.process(self.request)['excluded_hits'])

    def test_rotated_layout_is_kept_for_review_instead_of_guessing_its_background(self):
        self.background_pdf(rotation=90)
        result = worker.process(self.request)
        self.assertEqual([], result['excluded_hits'])
        self.assertTrue(result['background_review_hits'])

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
