<?php

declare(strict_types=1);

use App\Dto\Platforms\Eis\EisPolicy;
use App\Enums\Procurement\DetailSnapshotStatus;
use App\Services\Platforms\Eis\Card\DocumentsParser;
use App\Services\Procurement\Platform\Contracts\DocumentUrlPolicy;
use Illuminate\Support\Facades\Log;

function documentsFixtureHtml(): string
{
    return file_get_contents(base_path('tests/Fixtures/Platforms/Eis/Card/documents.html'));
}

test('parse разбирает документы вкладки documents с external_id из ссылки filestore на реальной вёрстке', function () {
    $snapshot = app(DocumentsParser::class)->parse(documentsFixtureHtml());
    $documents = $snapshot->documents;

    expect($snapshot->status)->toBe(DetailSnapshotStatus::Complete)
        ->and($documents)->toHaveCount(6);

    foreach ($documents as $document) {
        expect($document->title)->not->toBe('')
            ->and($document->sourceUrl)->not->toBeNull()->not->toBe('')
            ->and($document->externalId)->not->toBeNull()->not->toBe('');
    }

    expect($documents[0]->title)->toBe('НМЦК размещение информационного сообщения на страницах на 2025 год.xls')
        ->and($documents[0]->kind)->toBeNull()
        ->and($documents[0]->externalId)->toBe('F160E393C87D4C65ACEDF22204D1A9C9')
        ->and($documents[0]->sourceUrl)->toBe(
            'https://zakupki.gov.ru/44fz/filestore/public/1.0/download/priz/file.html?uid=F160E393C87D4C65ACEDF22204D1A9C9',
        );

    expect($documents[5]->title)->toBe('Электронный документ, полученный из внешней системы.xml')
        ->and($documents[5]->externalId)->toBe('074262DCAA9B432E9530FB242D4E619F');
});

test('parse пропускает строку без файла-ссылки', function () {
    $html = preg_replace(
        '#<span class="section__value">\s*<a href="https://zakupki\.gov\.ru/44fz/filestore/public/1\.0/download/priz/file\.html\?uid=074262DCAA9B432E9530FB242D4E619F"[^>]*>.*?</a>\s*</span>#s',
        '<span class="section__value">—</span>',
        documentsFixtureHtml(),
    );

    $snapshot = app(DocumentsParser::class)->parse($html);
    $documents = $snapshot->documents;

    expect($snapshot->status)->toBe(DetailSnapshotStatus::Incomplete)
        ->and($documents)->toHaveCount(5)
        ->and(array_column($documents, 'externalId'))->not->toContain('074262DCAA9B432E9530FB242D4E619F');
});

test('parse помечает отсутствующий контейнер прикреплённых файлов как incomplete', function () {
    $snapshot = app(DocumentsParser::class)->parse('<html><body>нет документов</body></html>');

    expect($snapshot->status)->toBe(DetailSnapshotStatus::Incomplete)
        ->and($snapshot->documents)->toBe([]);
});

test('parse помечает selector drift с нераспознанными filestore ссылками как incomplete', function () {
    Log::spy();

    $html = str_replace('blockFilesTabDocs', 'someRenamedBlock', documentsFixtureHtml());

    $snapshot = app(DocumentsParser::class)->parse($html);

    expect($snapshot->status)->toBe(DetailSnapshotStatus::Incomplete)
        ->and($snapshot->documents)->toBe([]);

    Log::shouldHaveReceived('warning')
        ->withArgs(fn (string $message, array $context): bool => str_contains($message, 'не содержит контейнер вложений') && $context['filestore_links'] === 6)
        ->once();
});

test('parse считает пустой подтверждённый контейнер complete snapshot', function () {
    $snapshot = app(DocumentsParser::class)->parse('<div class="blockFilesTabDocs"></div>');

    expect($snapshot->status)->toBe(DetailSnapshotStatus::Complete)
        ->and($snapshot->documents)->toBe([]);
});

test('parse отклоняет абсолютную ссылку вне allowlist как failed snapshot', function (): void {
    $html = '<div class="blockFilesTabDocs"><div class="attachment"><span class="section__value">'.
        '<a href="https://127.0.0.1/filestore?uid=ssrf" title="test.pdf">test.pdf</a>'.
        '</span></div></div>';

    $snapshot = app(DocumentsParser::class)->parse($html);

    expect($snapshot->status)->toBe(DetailSnapshotStatus::Failed)
        ->and($snapshot->documents)->toBe([]);
});

test('parse поддерживает 223-ФЗ, все 44-ФЗ подсистемы, legacy pgz и protocol-relative ссылки', function (): void {
    $html = <<<'HTML'
        <div class="blockFilesTabDocs">
          <div class="attachment"><span class="section__value"><a href="/223/purchase/public/download/download.html?id=998877&amp;epz=true" title="Документация 223-ФЗ.docx">Документация 223-ФЗ.docx</a></span></div>
          <div class="attachment"><span class="section__value"><a href="//zakupki.gov.ru/44fz/filestore/public/1.0/download/rgk2/file.html?uid=AABBCCDDEEFF00112233445566778899" title="Контракт.pdf">Контракт.pdf</a></span></div>
          <div class="attachment"><span class="section__value"><a href="/pgz/documentdownload?documentId=445566" title="Архив.zip">Архив.zip</a></span></div>
          <div class="attachment"><span class="section__value"><a href="/epz/main/public/download/downloadDocument.html?id=778899" title="Приказ.pdf">Приказ.pdf</a></span></div>
        </div>
        HTML;

    $snapshot = app(DocumentsParser::class)->parse($html);

    expect($snapshot->status)->toBe(DetailSnapshotStatus::Complete)
        ->and($snapshot->documents)->toHaveCount(4)
        ->and($snapshot->documents[0]->externalId)->toBe('223:purchase:998877')
        ->and($snapshot->documents[0]->sourceUrl)->toBe('https://zakupki.gov.ru:443/223/purchase/public/download/download.html?id=998877&epz=true')
        ->and($snapshot->documents[1]->externalId)->toBe('AABBCCDDEEFF00112233445566778899')
        ->and($snapshot->documents[1]->sourceUrl)->toBe('https://zakupki.gov.ru/44fz/filestore/public/1.0/download/rgk2/file.html?uid=AABBCCDDEEFF00112233445566778899')
        ->and($snapshot->documents[2]->externalId)->toBe('pgz:445566')
        ->and($snapshot->documents[3]->externalId)->toBe('epz:778899');
});

test('parse извлекает docDescription/kind из строки и соседнего заголовка секции, игнорируя общий заголовок «Прикрепленные файлы»', function (): void {
    $html = <<<'HTML'
        <div class="row no-gutters notice-documents blockInfo__section">
          <div class="col-sm-6 b-r">
            <div class="section__title">Извещение об осуществлении закупки</div>
          </div>
          <div class="col-sm-6">
            <div class="blockFilesTabDocs">
              <div class="section__title mb-3">Прикрепленные файлы</div>
              <div class="attachment row" data-doc-description="Обоснование НМЦК">
                <span class="section__value"><a href="https://zakupki.gov.ru/44fz/filestore/public/1.0/download/priz/file.html?uid=11111111111111111111111111111111" title="nmck.xlsx">nmck.xlsx</a></span>
              </div>
              <div class="attachment row">
                <span class="docDescription">Проект   контракта</span>
                <span class="section__value"><a href="https://zakupki.gov.ru/44fz/filestore/public/1.0/download/priz/file.html?uid=22222222222222222222222222222222" title="contract.docx">contract.docx</a></span>
              </div>
              <div class="attachment row">
                <span class="section__value"><a href="https://zakupki.gov.ru/44fz/filestore/public/1.0/download/priz/file.html?uid=33333333333333333333333333333333" title="notice.pdf">notice.pdf</a></span>
              </div>
            </div>
          </div>
        </div>
        HTML;

    $snapshot = app(DocumentsParser::class)->parse($html);

    expect($snapshot->status)->toBe(DetailSnapshotStatus::Complete)
        ->and($snapshot->documents)->toHaveCount(3)
        ->and($snapshot->documents[0]->kind)->toBe('Обоснование НМЦК')
        ->and($snapshot->documents[1]->kind)->toBe('Проект контракта')
        ->and($snapshot->documents[2]->kind)->toBe('Извещение об осуществлении закупки');

    // Общий заголовок «Прикрепленные файлы» без описания секции или строки не должен попадать в kind.
    $genericOnly = <<<'HTML'
        <div class="row no-gutters notice-documents blockInfo__section">
          <div class="col-sm-6">
            <div class="blockFilesTabDocs">
              <div class="section__title mb-3">Прикрепленные файлы</div>
              <div class="attachment row">
                <span class="section__value"><a href="https://zakupki.gov.ru/44fz/filestore/public/1.0/download/priz/file.html?uid=44444444444444444444444444444444" title="tz.doc">tz.doc</a></span>
              </div>
            </div>
          </div>
        </div>
        HTML;

    $genericSnapshot = app(DocumentsParser::class)->parse($genericOnly);
    expect($genericSnapshot->documents[0]->kind)->toBeNull();
});

test('в одной строке доступны все файлы и их собственные заголовки, повторы не закрывают пропуск', function (bool $universal): void {
    $parser = $universal ? app(DocumentsParser::class) : new DocumentsParser(
        app(DocumentUrlPolicy::class),
        app(EisPolicy::class),
    );
    $html = <<<'HTML'
        <div class="blockFilesTabDocs">
          <div class="attachment" data-kind="Приложения"><span class="section__value">
            <a href="/44fz/filestore/file.html?uid=doc1">Объёмы</a>
            <a href="/44fz/filestore/file.html?uid=doc2">Расценки</a>
            <a href="/44fz/filestore/file.html?uid=doc1">Дубликат</a>
          </span></div>
        </div>
        HTML;
    $snapshot = $parser->parse($html, strict: true);
    expect($snapshot->status)->toBe(DetailSnapshotStatus::Complete)
        ->and(array_column($snapshot->documents, 'externalId'))->toBe(['doc1', 'doc2'])
        ->and(array_column($snapshot->documents, 'title'))->toBe(['Объёмы', 'Расценки'])
        ->and(array_column($snapshot->documents, 'kind'))->toBe(['Приложения', 'Приложения']);
    $missing = str_replace('</span></div>', '</span></div><div class="attachment"></div>', $html);
    expect($parser->parse($missing, strict: true)->status)->toBe(DetailSnapshotStatus::Incomplete);
})->with([true, false]);
