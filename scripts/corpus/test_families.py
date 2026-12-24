import unittest

from families import describe


def features(title, **attrs):
    return describe(dict(title=title, **attrs))


class FamilyTest(unittest.TestCase):
    def test_normalization_across_revisions_and_sources(self):
        reference = features('Приложение № 001. Локальный сметный расчёт РИМ.xls')
        for title in (
            'ПРИЛ.   8  Л.С.Р. РИМ 2 редакция.xlsx',
            'ЛСР 02-02 ресурсно-индексный метод (испр.).xls.xls',
            "Prilozhenie #3 Lokal'nyy smetnyy raschet RIM v2.pdf",
            'ЛCP РИМ.xls',  # Latin look-alikes
        ):
            with self.subTest(title=title):
                observed = features(title, platform_id=6, source_document_key='other')
                self.assertEqual(reference['family'], observed['family'])
                self.assertIn('rim', observed['signals'])
        self.assertIn('revision', features('ЛСР v2.0.pdf')['signals'])

    def test_semantic_markers_are_not_lost_with_numbers(self):
        names = ['ЛСР', 'ЛСР РИМ', 'ЛСР МДС', 'ЛСР БИМ', 'ЛСР этап 1', 'ЛСР этап 2',
                 'ЛСР раздел №1', 'ЛСР раздел №2', 'ЛСР стадия РД', 'ЛСР стадия П',
                 'ЛСР 1, ЛСР 2', 'ССР']
        self.assertEqual(len(names), len({features(name)['family'] for name in names}))

    def test_estimate_and_confusing_non_estimate_hints(self):
        for title, group in {
            'акт КС-2': 'ks2', 'КС3': 'ks3', 'Ведомость объёмов работ': 'vor',
            'ССРСС': 'ssr', 'Объектная смета': 'osr', 'Проект договора': 'contract',
            'Техническое задание': 'spec', 'НМЦК': 'price', 'Смета.xls': 'estimate',
            'рассмотрение': 'other', 'Архив.tar.gz': 'archive',
        }.items():
            with self.subTest(title=title):
                self.assertEqual(group, features(title)['group'])
        self.assertIn('mixed', features('Контракт с ЛСР')['signals'])
        self.assertIn('multiple', features('Комплект смет')['signals'])

    def test_archives_and_double_extensions(self):
        reference = features('Смета.7z.001', extension='001')
        self.assertEqual('7z', reference['format'])
        for name in ('Смета.part002.rar', 'Смета.r00', 'Смета.z01', 'Смета.zip.002'):
            observed = features(name, parent_document_id=10)
            self.assertEqual(reference['family'], observed['family'])
            self.assertTrue({'nested', 'archive', 'multipart', 'attachment'} <= set(observed['signals']))
        observed = features('scan.xls.pdf', extension='XLSX')
        self.assertEqual('xlsx', observed['format'])
        self.assertTrue({'double_ext', 'ext_conflict', 'scan'} <= set(observed['signals']))

    def test_sparse_rows_and_fixed_vocabulary(self):
        for title in (None, 'Приложение №3', '1234.PDF', 'IMG_092.jpg',
                      '12345678-abcd-4321-abcd-12345678abcd.docx'):
            self.assertTrue(features(title)['vague'])
        self.assertEqual('unknown', describe({})['format'])
        observed = features('Приложение private', extension='private', error='private URL')
        self.assertNotIn('private', str(observed))
        self.assertEqual('other', observed['format'])

    def test_hint_sources_are_independent_of_size(self):
        observed = features('Скан. Поворот и продолжение.pdf', size_bytes=None,
                            page_count=50, token_estimate=50000, version_count=2,
                            error='ocr_failed, empty_parse, orphan_resource, totals_mismatch')
        self.assertEqual(sorted(['prior_error', 'scan', 'rotated', 'continuation', 'ocr', 'empty',
                                 'orphan', 'totals', 'many_pages', 'many_tokens', 'versions']),
                         observed['signals'])
        observed = features('Многоуровневая шапка. Скрытые листы. Формулы, OLE.xlsm')
        self.assertEqual(['embedded', 'formula', 'headers', 'hidden', 'macro'], observed['signals'])
        for ext in ('gge', 'gsfx', 'arps'):
            self.assertEqual(['native'], features('1.' + ext)['signals'])


if __name__ == '__main__':
    unittest.main()
