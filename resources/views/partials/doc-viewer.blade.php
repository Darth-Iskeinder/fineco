{{-- Просмотрщик документа, как в БухЗадачнике. PDF и картинки рисует сам браузер по ссылке
     с ?inline=1. Excel он не умеет вовсе, поэтому таблицу разбирает сервер, а тут она
     превращается в обычную таблицу.

     Общий для «Все сверки» и «Закрытия месяца» (вынесен 09.12.2026). Компонент страницы
     должен включать состояние docViewerState(). --}}
<div x-show="docViewer.show"
     x-transition:enter="ease-out duration-150"
     x-transition:enter-start="opacity-0"
     x-transition:enter-end="opacity-100"
     class="fixed inset-0 z-[60] flex flex-col bg-black/70 p-3 sm:p-6"
     @click.self="closeDocViewer()"
     style="display:none">
    <div class="w-full max-w-5xl mx-auto flex flex-col flex-1 min-h-0 bg-white rounded-2xl shadow-2xl overflow-hidden">
        <div class="flex items-center gap-3 px-4 py-3 border-b border-slate-100 flex-shrink-0">
            <svg x-show="!docViewer.sheet" class="w-5 h-5 text-slate-400 flex-shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"/></svg>
            <svg x-show="docViewer.sheet" class="w-5 h-5 text-emerald-500 flex-shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 7h6m0 10v-3m-3 3h.01M9 17h.01M9 14h.01M12 14h.01M15 11h.01M12 11h.01M9 11h.01M7 21h10a2 2 0 002-2V5a2 2 0 00-2-2H7a2 2 0 00-2 2v14a2 2 0 002 2z"/></svg>
            <p class="text-sm font-medium text-slate-700 truncate flex-1" x-text="docViewer.name"></p>
            <a :href="docViewer.url.replace('?inline=1', '')" title="Скачать"
               class="flex-shrink-0 p-1.5 rounded-lg text-slate-400 hover:text-slate-600 hover:bg-slate-100 transition-colors">
                <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-4l-4 4m0 0l-4-4m4 4V4"/></svg>
            </a>
            <a :href="docViewer.tabUrl" target="_blank" title="Открыть в новой вкладке"
               class="flex-shrink-0 p-1.5 rounded-lg text-slate-400 hover:text-slate-600 hover:bg-slate-100 transition-colors">
                <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 6H6a2 2 0 00-2 2v10a2 2 0 002 2h10a2 2 0 002-2v-4M14 4h6m0 0v6m0-6L10 14"/></svg>
            </a>
            <button type="button" @click="closeDocViewer()" title="Закрыть"
                    class="flex-shrink-0 p-1.5 rounded-lg text-slate-400 hover:text-slate-600 hover:bg-slate-100 transition-colors">
                <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/></svg>
            </button>
        </div>
        {{-- Содержимое создаём только когда просмотрщик открыт: иначе браузер тянет файл заранее --}}
        <template x-if="docViewer.show && !docViewer.sheet">
            <iframe :src="docViewer.url" :title="docViewer.name" class="flex-1 w-full min-h-0 border-0"></iframe>
        </template>
        <template x-if="docViewer.show && docViewer.sheet">
            @include('partials.sheet-preview', ['state' => 'sheetView'])
        </template>
    </div>
</div>

@once
    @push('scripts')
<script>
    /**
     * Просмотр документов прямо на странице автоаудита, чтобы сверять числа, не скачивая
     * файлы. Окно то же, что в БухЗадачнике, и права на файл проверяет тот же контроллер.
     */
    function docViewerState() {
        return {
            docViewer: { show: false, name: '', url: '', tabUrl: '', sheet: false },
            sheetView: sheetPreview(),

            isSheetDoc(doc) {
                return /\.(xlsx?|xlsm|ods|csv)$/i.test(doc?.name || '');
            },

            /** Что умеем показать: PDF, текст и картинки рисует браузер, таблицы разбирает сервер. */
            canPreviewDoc(doc) {
                return /\.(pdf|txt|log|jpe?g|png|gif|webp|bmp)$/i.test(doc?.name || '') || this.isSheetDoc(doc);
            },

            /** «Открыть во вкладке»: таблице нужна наша страница, .xlsx во вкладке браузер просто скачает. */
            docTabUrl(doc) {
                return this.isSheetDoc(doc) ? doc.url + '/sheet/view' : doc.url + '?inline=1';
            },

            /**
             * Клик по имени документа. Ctrl/Cmd/Shift и среднюю кнопку не перехватываем: пусть
             * браузер откроет вкладку сам. То, что показать не можем, скачивается как раньше.
             */
            openDocFromLink(event, doc) {
                if (event.ctrlKey || event.metaKey || event.shiftKey || event.button !== 0 || !this.canPreviewDoc(doc)) {
                    return;
                }

                event.preventDefault();

                // inline=1: единственный режим, в котором контроллер отдаёт файл для показа, а не скачивания.
                this.docViewer = {
                    show: true,
                    name: doc.name,
                    url: doc.url + '?inline=1',
                    tabUrl: this.docTabUrl(doc),
                    sheet: this.isSheetDoc(doc),
                };

                if (this.docViewer.sheet) {
                    this.sheetView.load(doc);
                }
            },

            closeDocViewer() {
                this.docViewer = { show: false, name: '', url: '', tabUrl: '', sheet: false };
                this.sheetView.reset();
            },
        };
    }
</script>
    @endpush
@endonce
