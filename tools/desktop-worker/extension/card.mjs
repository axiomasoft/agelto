// Shared by the browser worker and the operator's extension.
export function sourceProblem() {
    if (location.origin !== 'https://zakupki.gov.ru' || document.querySelector('.cardMainInfo__purchaseLink')) return null;
    const body = document.body?.innerText ?? '';
    const text = (document.title + '\n' + body.slice(0, 12000)).replace(/\s+/gu, ' ');
    if (/не удалось (?:подтвердить|определить),? что запрос выполнен пользователем/iu.test(text)) return 'verification_failed';
    if (/(?:сайт|портал|еис) (?:временно )?(?:находится |закрыт )?на реконструкции|(?:ведутся|проводятся|выполняются|идут) (?:плановые |внеплановые )?(?:регламентные|технические|профилактические) работы/iu.test(text) ||
        [document.title, ...body.split('\n').slice(0, 4)].some(line => /^(?:технические|регламентные) работы[.!]?$/iu.test(line.trim()))) return 'maintenance';
    if (/внутренняя ошибка сервера|internal server error/iu.test(text) ||
        /^произошла ошибка[.!]?$/iu.test(document.title.trim())) return 'eis_error_page';
    return null;
}

// Evaluated inside the browser page. Keep all dependencies inside the function.
export function readCommonInfo(expectedUrl) {
    const url = new URL(location.href);
    const expected = new URL(expectedUrl);
    const numbers = url.searchParams.getAll('regNumber');
    const expectedNumber = expected.searchParams.get('regNumber');
    if (url.origin !== 'https://zakupki.gov.ru' || url.pathname !== expected.pathname ||
        !/^\/epz\/order\/notice\/[a-z\d_-]+\/view\/common-info\.html$/i.test(url.pathname) ||
        numbers.length !== 1 || !/^\d{19}$/.test(numbers[0]) || numbers[0] !== expectedNumber) {
        return { error: 'Откройте вкладку «Общая информация» нужной закупки по 44-ФЗ.' };
    }

    const identityNodes = document.querySelectorAll('.cardMainInfo__purchaseLink');
    const domNumber = identityNodes.length === 1
        ? identityNodes[0].textContent.trim().replace(/^№\s*/u, '')
        : '';
    if (domNumber !== numbers[0]) {
        return { error: 'На странице отсутствует однозначный номер назначенной закупки.' };
    }

    const fields = [];
    for (const section of document.querySelectorAll('section.blockInfo__section')) {
        const label = section.querySelector(':scope > .section__title')?.innerText.trim();
        const value = section.querySelector(':scope > .section__info')?.innerText.trim();
        if (label && value) fields.push({ label, value });
    }
    if (!fields.some(({ label, value }) =>
        label.includes('Идентификационный код закупки') && /^(?:\s*\d){36}\s*$/.test(value))) {
        return { error: 'В карточке отсутствует читаемый ИКЗ. Проверьте содержимое вкладки.' };
    }
    return { schema: 'eis.common_info_fields.v1', regNumber: numbers[0], fields };
}
