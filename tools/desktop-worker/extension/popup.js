import {readCommonInfo, sourceProblem} from './card.mjs';

const status = document.querySelector('#status');
const open = document.querySelector('#open');
const capture = document.querySelector('#capture');
let work;

async function request(message) {
    const reply = await chrome.runtime.sendMessage(message);
    if (!reply || reply.error) throw new Error(reply?.error || 'Нет соединения с Agelto');
    return reply.data;
}

function formatProxyNote(proxy) {
    if (!proxy || proxy.status === 'unmanaged') return '';
    switch (proxy.status) {
        case 'applied':
            return ` Прокси: ${proxy.applied_generation || 'активен'}.`;
        case 'pending_drain':
            return ' Запланировано обновление прокси после текущей карточки.';
        case 'blocked':
            return ` Прокси заблокирован (${proxy.error || 'маршрут недоступен'}). Прямой выход запрещён.`;
        case 'proxy_auth_failed':
            return ' Ошибка авторизации прокси (HTTP 407). Выдача заданий остановлена.';
        case 'proxy_conflict':
            return ' Конфликт настроек прокси в браузере. Выдача заданий остановлена.';
        case 'pending_sync':
            return ' Синхронизация прокси…';
        default:
            return ` Прокси: ${proxy.status}${proxy.error ? ' (' + proxy.error + ')' : ''}.`;
    }
}

async function refresh() {
    const state = await request({method:'status'});
    work = state.work;
    const proxyNote = formatProxyNote(state.proxy);
    const policyNote =
        state.managedPolicy && state.managedPolicy.ok === false
            ? ' ⚠ Политика браузера не установлена (после перезапуска расширение может отключиться).'
            : '';
    const versionNote =
        state.extensionVersionCheck && state.extensionVersionCheck.upToDate === false
            ? ` ⚠ Устаревшая версия расширения (v${state.extensionVersionCheck.actual || '?'}, требуется v${state.extensionVersionCheck.expected}). Обновите расширение.`
            : '';
    status.textContent = 'Профиль ' + state.profile + '. ' +
        (state.maintenance
            ? 'ЕИС на обслуживании.'
            : work
                ? 'Задание получено.'
                : 'Нет ожидающих заданий.') + proxyNote + policyNote + versionNote;
    open.hidden = !work;
    capture.disabled = !work;
    if (work && typeof work.url === 'string' && work.url.startsWith('https://zakupki.gov.ru/')) {
        open.href = work.url;
        open.textContent = 'Открыть закупку № ' + work.number;
    } else if (work) {
        open.hidden = true;
        open.removeAttribute('href');
    }
}

capture.addEventListener('click', async () => {
    capture.disabled = true;
    try {
        const [tab] = await chrome.tabs.query({active:true,currentWindow:true});
        if (tab?.url !== work.url) throw new Error('Откройте карточку назначенной закупки.');
        const target = {tabId:tab.id};
        const [problem] = await chrome.scripting.executeScript({target,func:sourceProblem});
        if (problem.result) {
            await request({method:'problem',work:work.id,url:tab.url,reason:problem.result});
            const messages = {
                maintenance: 'Записаны технические работы ЕИС. Локальная очередь приостановлена.',
                eis_error_page: 'Записана ошибка карточки ЕИС. Задание приостановлено.',
                verification_failed: 'Записан отказ проверки пользователя. Доступен ручной импорт HTML.'
            };
            status.textContent = messages[problem.result] || 'Состояние страницы записано. Задание остановлено.';
            open.hidden = true;
            work = null;
            return;
        }
        const [identity] = await chrome.scripting.executeScript({target,func:() => {
            const nodes = document.querySelectorAll('.cardMainInfo__purchaseLink');
            return nodes.length === 1 ? nodes[0].textContent.trim().replace(/^№\s*/u,'') : '';
        }});
        if (!identity.documentId || identity.result !== work.number) throw new Error('На странице нет номера назначенной закупки.');
        const [result] = await chrome.scripting.executeScript({
            target:{tabId:tab.id,documentIds:[identity.documentId]},func:readCommonInfo,args:[work.url]
        });
        if (!result.result?.fields) throw new Error(result.result?.error || 'Данные карточки недоступны.');
        await request({method:'capture',work:work.id,url:tab.url,card:result.result});
        status.textContent = 'Карточка № ' + work.number + ' сохранена в Agelto.';
        open.hidden = true;
    } catch (error) {
        status.textContent = error.message;
        capture.disabled = false;
    }
});
refresh().catch(error => { status.textContent = error.message; });
