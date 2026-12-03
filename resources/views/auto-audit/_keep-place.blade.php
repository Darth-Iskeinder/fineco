{{-- Место на странице после «Принять» и «Не принято» (03.12.2026).

     Решение уходит обычной формой, сервер возвращает на ту же ссылку, и браузер открывал
     страницу с самого верха: к следующей строке приходилось листать заново. Теперь форма с
     data-keep-place="<id элемента>" перед отправкой запоминает, где этот элемент стоял на
     экране, а после возврата страница прокручивается так, чтобы он встал туда же. Сдвиг
     от плашки «Принято» сверху так тоже учитывается. Если элемента больше нет (строка
     ушла из фильтра «Без ответа», вопрос ушёл из очереди), возвращаемся на ту же высоту.

     data-keep-card="<клиент>|<месяц>": решение принято в карточке клиента на «По клиентам»,
     после возврата карточка открывается снова (её читает autoAuditClients).
     data-keep-expand: очередь была развёрнута, разворачиваем снова.

     При ошибке место не возвращаем: она показана вверху страницы, её надо увидеть.
     Запомненное живёт до первой загрузки и только для той же ссылки. --}}
<script>
    window.autoAuditKeep = (() => {
        const KEY = 'autoAudit.keepPlace';
        const here = location.pathname + location.search;

        document.addEventListener('submit', (event) => {
            const form = event.target.closest('form[data-keep-place]');

            if (!form) {
                return;
            }

            const anchor = document.getElementById(form.dataset.keepPlace);

            sessionStorage.setItem(KEY, JSON.stringify({
                path: here,
                anchor: form.dataset.keepPlace,
                top: anchor ? anchor.getBoundingClientRect().top : null,
                y: window.scrollY,
                card: form.dataset.keepCard || null,
                expand: form.dataset.keepExpand || null,
            }));
        });

        let saved = null;

        try {
            saved = JSON.parse(sessionStorage.getItem(KEY) || 'null');
        } catch (e) {
        }

        sessionStorage.removeItem(KEY);

        @if (session('error') || $errors->any())
            saved = null; // ошибка вверху страницы, её надо увидеть
        @endif

        if (!saved || saved.path !== here) {
            return {};
        }

        // Ждём полной загрузки: до неё высота страницы ещё меняется.
        window.addEventListener('load', () => {
            const anchor = saved.anchor ? document.getElementById(saved.anchor) : null;
            const y = anchor && saved.top !== null
                ? anchor.getBoundingClientRect().top + window.scrollY - saved.top
                : saved.y;

            window.scrollTo({ top: Math.max(0, y), behavior: 'instant' });
        });

        return {
            card: saved.card ? { client: saved.card.split('|')[0], month: saved.card.split('|')[1] } : null,
            expand: saved.expand,
        };
    })();
</script>
