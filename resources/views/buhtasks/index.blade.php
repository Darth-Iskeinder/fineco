@extends('layouts.app')

@section('title', 'БухЗадачник')
@section('page-title', 'БухЗадачник')

@section('content')

{{-- Сроки по клиентам: агенда по срочности (выход воркера напоминаний) --}}
<div x-data="taskReminders({{ json_encode($reminders) }}, {{ json_encode($reminderCounts) }})" x-cloak class="mb-6">
    <template x-if="items.length > 0">
        <div class="bg-white rounded-2xl shadow-sm border border-slate-200/50 overflow-hidden">
            {{-- Компактная шапка: всегда видна, по клику раскрывает список --}}
            <button type="button" @click="toggle()"
                    class="w-full px-5 py-3 flex items-center gap-2.5 text-left hover:bg-slate-50/60 transition-colors">
                <svg class="w-5 h-5 text-indigo-500 flex-shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M15 17h5l-1.405-1.405A2.032 2.032 0 0118 14.158V11a6.002 6.002 0 00-4-5.659V5a2 2 0 10-4 0v.341C7.67 6.165 6 8.388 6 11v3.159c0 .538-.214 1.055-.595 1.436L4 17h5m6 0v1a3 3 0 11-6 0v-1m6 0H9"/></svg>
                <h2 class="text-sm font-bold text-slate-900 flex-shrink-0">Сроки по клиентам</h2>

                {{-- Счётчики по срочности (показываем только ненулевые) --}}
                <div class="flex items-center gap-1.5 flex-wrap">
                    <span x-show="counts.overdue > 0" class="inline-flex items-center px-2 py-0.5 rounded-full text-xs font-semibold bg-red-100 text-red-700" x-text="'Просрочено ' + counts.overdue"></span>
                    <span x-show="counts.today > 0" class="inline-flex items-center px-2 py-0.5 rounded-full text-xs font-semibold bg-orange-100 text-orange-700" x-text="'Сегодня ' + counts.today"></span>
                </div>

                <span class="ml-auto flex items-center gap-1.5 text-xs text-slate-400 flex-shrink-0">
                    <span x-text="open ? 'скрыть' : 'показать'"></span>
                    <svg class="w-4 h-4 transition-transform" :class="open ? 'rotate-180' : ''" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7"/></svg>
                </span>
            </button>

            {{-- Раскрывающийся список: агенда по срочности, с ограничением высоты --}}
            <div x-show="open"
                 x-transition:enter="transition ease-out duration-150"
                 x-transition:enter-start="opacity-0" x-transition:enter-end="opacity-100"
                 class="border-t border-slate-100">
                <div class="max-h-[22rem] overflow-y-auto divide-y divide-slate-100">
                    <template x-for="group in groups" :key="group.key">
                        <template x-if="group.items.length > 0">
                            <div>
                                <div class="px-6 py-2 text-xs font-semibold uppercase tracking-wider flex items-center gap-2" :class="group.headClass">
                                    <span x-text="group.label"></span>
                                    <span class="opacity-70" x-text="'(' + (group.key === 'overdue' ? counts.overdue : counts.today) + ')'"></span>
                                </div>

                                <div class="divide-y divide-slate-50">
                                    <template x-for="(r, i) in group.items" :key="group.key + '|' + i">
                                        <div class="flex items-center gap-3 px-6 py-3" :class="group.rowClass">
                                            <div class="flex-1 min-w-0">
                                                <p class="text-sm font-medium text-slate-800 truncate" :title="r.name + (r.branch_label ? ' — ' + r.branch_label : '')">
                                                    <span x-text="r.name"></span>
                                                    <span x-show="r.branch_label" class="text-purple-600 font-normal" x-text="r.branch_label ? '· ' + r.branch_label : ''"></span>
                                                </p>
                                                <p class="text-xs text-slate-500 truncate" x-text="r.client_name"></p>
                                            </div>
                                            <div class="text-right flex-shrink-0">
                                                <p class="text-sm font-semibold" :class="group.dateClass" x-text="fmtDate(r.due_date)"></p>
                                                <p class="text-xs" :class="group.dateClass" x-text="relLabel(r)"></p>
                                            </div>
                                        </div>
                                    </template>
                                </div>
                            </div>
                        </template>
                    </template>
                </div>
                <div x-show="(counts.overdue + counts.today) > items.length"
                     class="px-6 py-2.5 text-xs text-slate-400 border-t border-slate-100 bg-slate-50/40">
                    Показаны первые <span x-text="items.length"></span> из <span x-text="counts.overdue + counts.today"></span> — остальные закрывайте в таблице задач ниже
                </div>
            </div>

        </div>
    </template>
</div>

{{-- Вопросы автоаудита к этому бухгалтеру. Отдельным блоком, а не аргументом buhTasks: у того
     их и так тринадцать, и порядок легко перепутать. --}}
<script type="application/json" id="audit-questions-data">@json($auditQuestions ?? [])</script>
<div x-data="buhTasks({{ json_encode($tasks) }}, {{ $year }}, {{ $month }}, {{ json_encode($allClients) }}, {{ json_encode($employees) }}, {{ $employee->id }}, {{ json_encode($catalog) }}, {{ $hasTeam ? 'true' : 'false' }}, {{ json_encode($assignedTasks) }}, {{ (int) $assignedAlertCount }}, {{ (int) $assignedDoneDays }}, {{ json_encode($employeeClients) }}, {{ \App\Services\AdhocAssignments::MAX_TASKS }})" x-cloak>

    {{-- Подсказка «поставлена на паузу»: у сотрудника идёт только один таймер, запуск
         новой задачи останавливает прежнюю. Без подсказки таймер просто «пропадал» бы. --}}
    <div x-show="clockNotice" x-transition.opacity style="display:none"
         class="fixed bottom-4 inset-x-0 z-[70] flex justify-center px-4 pointer-events-none">
        <div class="bg-slate-800 text-white text-sm rounded-xl shadow-lg px-4 py-3 max-w-sm" x-text="clockNotice"></div>
    </div>

    {{-- Шапка --}}
    <div class="flex items-center justify-between mb-2">
        <div class="flex items-center gap-2 text-sm text-slate-500">
            <span x-text="'Выполнено за месяц: ' + totalCompleted + ' из ' + totalTasks"></span>
            <div class="w-24 h-1.5 bg-slate-100 rounded-full overflow-hidden">
                <div class="h-full bg-emerald-400 rounded-full transition-all"
                     :style="'width:' + totalProgressPct + '%'"></div>
            </div>
        </div>

        <div class="flex items-center gap-3 flex-wrap">
            {{-- Кнопка создания задачи --}}
            <button @click="openCreateModal()"
                    class="inline-flex items-center gap-2 px-4 py-2 bg-indigo-600 text-white text-sm font-medium rounded-xl hover:bg-indigo-700 transition-colors shadow-sm">
                <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4"/></svg>
                Добавить задачу
            </button>

            <div class="flex items-center bg-slate-100 rounded-xl p-1 gap-1">
                <button @click="viewMode = 'list'"
                        :class="viewMode === 'list' ? 'bg-white shadow-sm text-indigo-600' : 'text-slate-500 hover:text-slate-700'"
                        class="flex items-center gap-2 px-4 py-2 rounded-lg text-sm font-medium transition-all">
                    <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 6h16M4 10h16M4 14h16M4 18h16"/></svg>
                    Список
                </button>
                <button @click="viewMode = 'checklist'"
                        :class="viewMode === 'checklist' ? 'bg-white shadow-sm text-indigo-600' : 'text-slate-500 hover:text-slate-700'"
                        class="flex items-center gap-2 px-4 py-2 rounded-lg text-sm font-medium transition-all">
                    <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
                    Чеклист
                </button>
                <button @click="viewMode = 'completed'"
                        :class="viewMode === 'completed' ? 'bg-white shadow-sm text-indigo-600' : 'text-slate-500 hover:text-slate-700'"
                        class="flex items-center gap-2 px-4 py-2 rounded-lg text-sm font-medium transition-all">
                    <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"/></svg>
                    Выполненные
                </button>
                {{-- Вкладка «Я поручил»: задачи, заведённые другим сотрудникам. Видна тем, кто поручал. --}}
                <template x-if="assignedTasks.length > 0">
                    <button @click="viewMode = 'assigned'"
                            :class="viewMode === 'assigned' ? 'bg-white shadow-sm text-indigo-600' : 'text-slate-500 hover:text-slate-700'"
                            class="flex items-center gap-2 px-4 py-2 rounded-lg text-sm font-medium transition-all">
                        <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4M7.835 4.697a3.42 3.42 0 001.946-.806 3.42 3.42 0 014.438 0 3.42 3.42 0 001.946.806 3.42 3.42 0 013.138 3.138 3.42 3.42 0 00.806 1.946 3.42 3.42 0 010 4.438 3.42 3.42 0 00-.806 1.946 3.42 3.42 0 01-3.138 3.138 3.42 3.42 0 00-1.946.806 3.42 3.42 0 01-4.438 0 3.42 3.42 0 00-1.946-.806 3.42 3.42 0 01-3.138-3.138 3.42 3.42 0 00-.806-1.946 3.42 3.42 0 010-4.438 3.42 3.42 0 00.806-1.946 3.42 3.42 0 013.138-3.138z"/></svg>
                        Я поручил
                        {{-- Цифра — только то, за чем нужно проследить: просрочено или ещё не начато --}}
                        <span x-show="assignedAlertCount > 0"
                              class="inline-flex items-center justify-center min-w-[1.25rem] h-5 px-1.5 rounded-full text-xs font-semibold bg-rose-100 text-rose-600"
                              x-text="assignedAlertCount"></span>
                    </button>
                </template>
            </div>
        </div>
    </div>

    {{-- Фильтры (только на вкладке «Список») --}}
    <div x-show="viewMode === 'list'" class="flex items-center gap-3 flex-wrap mb-4">
        {{-- Поиск: быстрее двух селектов, когда знаешь, что ищешь. Клавиша «/» ставит сюда курсор. --}}
        <div class="relative flex-1 min-w-[16rem] max-w-sm">
            <svg class="w-4 h-4 absolute left-3 top-1/2 -translate-y-1/2 text-slate-400 pointer-events-none" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-4.35-4.35M17 11a6 6 0 11-12 0 6 6 0 0112 0z"/></svg>
            <input type="search" x-model="listSearchInput" x-ref="listSearch"
                   @keydown.escape="listSearchInput = ''; listSearch = ''; $event.target.blur()"
                   placeholder="Поиск по задаче, компании…   /"
                   class="w-full pl-9 pr-3 py-2 border border-slate-200 rounded-xl text-sm bg-white focus:outline-none focus:ring-2 focus:ring-indigo-500/20 focus:border-indigo-500">
        </div>

        {{-- Срок: два переключателя «что горит». Повторное нажатие снимает фильтр, поэтому
             отдельная кнопка «Все» не нужна. Видны всегда, даже с нулём: «Сегодня 0» — это
             тоже ответ. С нулём кнопка не нажимается: незачем уводить на пустой экран.
             Счётчики считаются без учёта самого фильтра по сроку, иначе цифра меняла бы сама себя. --}}
        <div class="flex items-center gap-2">
            <template x-for="c in dueChips" :key="c.v">
                <button type="button"
                        @click="dueFilter = (dueFilter === c.v ? 'all' : c.v)"
                        :disabled="c.count === 0 && dueFilter !== c.v"
                        :class="dueFilter === c.v ? c.activeClass : (c.count === 0 ? c.emptyClass : c.idleClass)"
                        class="inline-flex items-center gap-1.5 px-3 py-2 rounded-xl border text-sm font-medium transition-colors disabled:cursor-default whitespace-nowrap">
                    <span x-text="c.label"></span>
                    <span class="text-xs opacity-80" x-text="c.count"></span>
                </button>
            </template>

            {{-- «Поручено мне» — рядом со срочностью, тем же поведением: повторное нажатие
                 снимает фильтр. Появляется только когда такие задачи есть: у большинства
                 сотрудников их нет, и пустая кнопка только занимала бы место. --}}
            <button type="button" x-show="assignedToMeCount > 0"
                    @click="assignedOnly = !assignedOnly"
                    {{-- Цвет свой, не как у срочности: красный и оранжевый уже заняты
                         просрочкой и «сегодня», а это про происхождение задачи, не про срок. --}}
                    :class="assignedOnly
                        ? 'bg-indigo-600 text-white border-indigo-600'
                        : 'bg-white text-slate-600 border-slate-200 hover:bg-slate-50'"
                    class="inline-flex items-center gap-1.5 px-3 py-2 rounded-xl border text-sm font-medium transition-colors whitespace-nowrap">
                <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M16 7a4 4 0 11-8 0 4 4 0 018 0zM12 14a7 7 0 00-7 7h14a7 7 0 00-7-7z"/></svg>
                <span>Поручено мне</span>
                <span class="text-xs opacity-80" x-text="assignedToMeCount"></span>
            </button>

            {{-- Тумблер «Задачи бухгалтеров»: подмешивает в список задачи бухгалтеров по моим
                 компаниям. Выключен по умолчанию, поэтому свой список выглядит как раньше.
                 От фильтра по компании не зависит: включил без компании: видишь всё по всем
                 своим компаниям, выбрал компанию, видишь только по ней. Видна кнопка только тем,
                 у кого такие задачи есть, то есть главбуху. --}}
            <button type="button" x-show="hasTeam && (!teamLoaded || teamRows.length > 0)"
                    @click="toggleTeam()"
                    :disabled="teamLoading"
                    :title="showTeam
                        ? 'Скрыть задачи бухгалтеров'
                        : 'Показать задачи бухгалтеров по моим компаниям'"
                    :class="showTeam
                        ? 'bg-slate-700 text-white border-slate-700'
                        : 'bg-white text-slate-600 border-slate-200 hover:bg-slate-50'"
                    class="inline-flex items-center gap-1.5 px-3 py-2 rounded-xl border text-sm font-medium transition-colors whitespace-nowrap">
                <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 20h5v-2a3 3 0 00-5.356-1.857M17 20H7m10 0v-2c0-.656-.126-1.283-.356-1.857M7 20H2v-2a3 3 0 015.356-1.857M7 20v-2c0-.656.126-1.283.356-1.857m0 0a5.002 5.002 0 019.288 0M15 7a3 3 0 11-6 0 3 3 0 016 0z"/></svg>
                <span>Задачи бухгалтеров</span>
                {{-- Число появляется после первой загрузки: заранее строки не считаем --}}
                <span class="text-xs opacity-80" x-text="teamLoading ? '…' : (teamLoaded ? teamRows.length : '')"></span>
            </button>

            {{-- Вопросы автоаудита показываются только по этой кнопке. В обычном списке их нет:
                 это разбор прошлых месяцев без срока, и два десятка строк над задачами мешали бы
                 ежедневной работе. О новых вопросах говорит карточка уведомлений. Кнопка видна,
                 только когда вопросы есть. --}}
            <button type="button" x-show="auditQuestions.length > 0"
                    @click="auditOnly = !auditOnly"
                    :class="auditOnly
                        ? 'bg-violet-600 text-white border-violet-600'
                        : 'bg-white text-violet-700 border-violet-200 hover:bg-violet-50'"
                    class="inline-flex items-center gap-1.5 px-3 py-2 rounded-xl border text-sm font-medium transition-colors whitespace-nowrap">
                <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m5.618-4.016A11.955 11.955 0 0112 2.944a11.955 11.955 0 01-8.618 3.04A12.02 12.02 0 003 9c0 5.591 3.824 10.29 9 11.622 5.176-1.332 9-6.03 9-11.622 0-1.042-.133-2.052-.382-3.016z"/></svg>
                <span>Автоаудит</span>
                <span class="text-xs opacity-80" x-text="auditQuestions.length"></span>
            </button>
        </div>

        <button x-show="listFiltersActive" @click="resetListFilters()"
                class="text-xs text-slate-400 hover:text-slate-600 underline">Сбросить</button>

        {{-- Просрочку выносим в счётчик отдельно: это первое, что нужно знать о своём списке --}}
        <span class="ml-auto text-sm text-slate-500 font-medium">
            <span x-text="visibleCount + ' задач'"></span>
            <span x-show="dueCounts.overdue > 0" class="text-red-600" x-text="' · ' + dueCounts.overdue + ' просрочено'"></span>
        </span>
    </div>

    {{-- Что сейчас отобрано воронками: в колонках виден только значок, а тут вся
         картина одной строкой, и каждое значение снимается на месте. --}}
    <div x-show="viewMode === 'list'">
        @include('partials.column-filter-chips', ['class' => 'flex flex-wrap items-center gap-1.5 mb-4'])
    </div>

    {{-- Подсказка про горизонт показа — только там, где виден активный набор задач.
         На вкладке «Выполненные» она противоречит содержимому (там история за 90 дней,
         и у неё своя шапка), поэтому скрыта. --}}
    <div x-show="viewMode !== 'completed'" class="flex items-center gap-1.5 mb-6 text-xs text-slate-400">
        <svg class="w-3.5 h-3.5 flex-shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
        <span>Показаны задачи текущего месяца и все просроченные. Выполненные исчезают из списка — их история во вкладке «Выполненные».</span>
    </div>

    {{-- Фильтры вкладки «Выполненные»: поиск + компания + период + исполнитель.
         Всё считается на клиенте по уже загруженной истории — без обращений к серверу. --}}
    <div x-show="viewMode === 'completed'" class="flex items-center gap-3 flex-wrap mb-4">
        {{-- Поиск: главный инструмент. Ищет по названию, компании, заметке и исполнителю сразу. --}}
        <div class="relative flex-1 min-w-[16rem] max-w-md">
            <svg class="w-4 h-4 absolute left-3 top-1/2 -translate-y-1/2 text-slate-400 pointer-events-none" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-4.35-4.35M17 11a6 6 0 11-12 0 6 6 0 0112 0z"/></svg>
            <input type="search" x-model="completedSearch"
                   placeholder="Поиск по задаче, компании, заметке…"
                   class="w-full pl-9 pr-3 py-2 border border-slate-200 rounded-xl text-sm bg-white focus:outline-none focus:ring-2 focus:ring-indigo-500/20 focus:border-indigo-500">
        </div>

        {{-- Компания: только те, что реально есть в истории, со счётчиками --}}
        <select x-model="completedClient"
                class="px-3 py-2 border border-slate-200 rounded-xl text-sm bg-white focus:outline-none focus:ring-2 focus:ring-indigo-500/20 focus:border-indigo-500">
            <option value="all" x-text="'Все компании (' + completed.length + ')'"></option>
            <template x-for="c in completedClientOptions" :key="c.id">
                <option :value="String(c.id)" x-text="c.name + ' (' + c.count + ')'"></option>
            </template>
        </select>

        {{-- Период выполнения: пресеты кнопками — частый вопрос «что закрыли за неделю» в одно нажатие --}}
        <div class="inline-flex bg-slate-100 rounded-xl p-1 gap-1">
            <template x-for="p in [{ v: 'all', l: 'Всё' }, { v: 'today', l: 'Сегодня' }, { v: 'd7', l: 'Неделя' }, { v: 'd30', l: 'Месяц' }]" :key="p.v">
                <button type="button" @click="completedPeriod = p.v"
                        :class="completedPeriod === p.v ? 'bg-white shadow-sm text-indigo-600' : 'text-slate-500 hover:text-slate-700'"
                        class="px-3 py-1.5 rounded-lg text-sm font-medium transition-all" x-text="p.l"></button>
            </template>
        </div>

        {{-- Только с документом: выключен по умолчанию, ничего не прячем без спроса.
             Переключатель — тот же, что в настройках услуг, чтобы вид был один на всё приложение.
             Кликается целиком, вместе с подписью. --}}
        <button type="button" role="switch" :aria-checked="completedWithDoc"
                @click="completedWithDoc = !completedWithDoc"
                :class="completedWithDoc ? 'text-indigo-700' : 'text-slate-500 hover:text-slate-700'"
                class="inline-flex items-center gap-2 px-1 py-2 text-sm font-medium transition-colors focus:outline-none">
            <span :class="completedWithDoc ? 'bg-indigo-600' : 'bg-slate-300'"
                  class="relative inline-flex h-6 w-11 flex-shrink-0 items-center rounded-full transition-colors">
                <span :class="completedWithDoc ? 'translate-x-6' : 'translate-x-1'"
                      class="inline-block h-4 w-4 transform rounded-full bg-white transition-transform"></span>
            </span>
            <span x-text="'Только с документом (' + completedWithDocCount + ')'"></span>
        </button>

        {{-- Исполнитель: только у главбуха — появляется, когда в истории есть чужие задачи --}}
        <select x-show="completedDoerOptions.length > 0" x-model="completedDoer"
                class="px-3 py-2 border border-slate-200 rounded-xl text-sm bg-white focus:outline-none focus:ring-2 focus:ring-indigo-500/20 focus:border-indigo-500">
            <option value="all" x-text="'Все исполнители (' + completed.length + ')'"></option>
            <option value="mine" x-text="'Мои задачи (' + completedMineCount + ')'"></option>
            <template x-for="d in completedDoerOptions" :key="d.id">
                <option :value="String(d.id)" x-text="d.name + ' (' + d.count + ')'"></option>
            </template>
        </select>

        <button x-show="completedFiltersActive" @click="resetCompletedFilters()"
                class="text-xs text-slate-400 hover:text-slate-600 underline">Сбросить</button>

        <span class="ml-auto text-sm text-slate-500 font-medium"
              x-text="completedFiltersActive
                        ? 'Найдено ' + filteredCompleted.length + ' из ' + completed.length
                        : completed.length + ' задач'"></span>
    </div>


    {{-- Нет задач --}}
    <div x-show="viewMode !== 'completed' && viewMode !== 'assigned' && tasks.length === 0 && !auditOnly"
         class="bg-white rounded-2xl border border-slate-200/50 shadow-sm px-6 py-16 text-center">
        <div class="w-14 h-14 bg-slate-100 rounded-full flex items-center justify-center mx-auto mb-4">
            <svg class="w-7 h-7 text-slate-400" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2"/></svg>
        </div>
        <p class="text-slate-500 text-sm">Нет задач. Добавьте внеплановую задачу или убедитесь, что у клиентов заполнены сметы и вы назначены на них.</p>
    </div>

    {{-- Все задачи скрыты фильтром (только список — у чеклиста свои фильтры) --}}
    <div x-show="viewMode === 'list' && tasks.length > 0 && !auditOnly && visibleCount === 0 && auditRows.length === 0"
         class="bg-white rounded-2xl border border-slate-200/50 shadow-sm px-6 py-10 text-center text-sm text-slate-400">
        Нет задач по выбранным фильтрам.
    </div>

    <div x-show="viewMode === 'completed' || viewMode === 'assigned' || (viewMode === 'checklist' && tasks.length > 0) || (viewMode === 'list' && (visibleCount > 0 || auditRows.length > 0))"
         class="bg-white rounded-2xl border border-slate-200/50 shadow-sm overflow-hidden">

        {{-- ===== РЕЖИМ СПИСОК ===== --}}
        <div x-show="viewMode === 'list'" class="overflow-x-auto">
            <table class="min-w-full divide-y divide-slate-200">
                <thead class="bg-slate-50">
                    <tr>
                        <th class="w-6 px-4 py-3"></th>
                        @include('partials.column-filter', ['key' => 'name', 'title' => 'Задача'])
                        @include('partials.column-filter', ['key' => 'client', 'title' => 'Компания'])
                        {{-- Исполнитель: колонка нужна только когда в списке есть чужие строки --}}
                        @include('partials.column-filter', ['key' => 'doer', 'title' => 'Исполнитель', 'show' => 'showTeam'])
                        @include('partials.column-filter', ['key' => 'periodicity', 'title' => 'Периодичность', 'sort' => 'due', 'wrap' => true])
                        @include('partials.column-filter', ['key' => 'reporting_period', 'title' => 'Отчётный период', 'sort' => 'period', 'wrap' => true])
                        {{-- Заметка исполнителя: чтобы не открывать карточку ради одной строки.
                             Колонка тянущаяся и обрезаемая (max-w-0 + w-full), поэтому ширину
                             таблицы она почти не увеличивает, а на узких экранах прячется совсем.
                             Подпись короткая намеренно: «Комментарий» одним словом не переносится
                             и задирал бы минимальную ширину колонки на 60 px. --}}
                        <th class="hidden xl:table-cell px-4 py-3 text-left text-xs font-medium text-slate-500 uppercase tracking-wider">Заметка</th>
                        {{-- «Время» уступает место «Исполнителю»: с двумя этими колонками таблица
                             перестаёт помещаться в экран, и крайняя уезжает под липкие «Действия».
                             В разрезе по команде секундомер и не нужен: у чужих задач он всё равно
                             пуст, а вопрос там про стадию, а не про минуты. --}}
                        <th x-show="!showTeam" class="px-4 py-3 text-left text-xs font-medium text-slate-500 uppercase tracking-wider whitespace-nowrap w-24">Время</th>
                        {{-- Колонка действий приклеена к правому краю: таблица шире экрана уже
                             на 1280, и кнопки «Старт»/«Стоп» уезжали за край. --}}
                        @include('partials.column-filter', [
                            'key' => 'status', 'title' => 'Действия', 'align' => 'right',
                            'thClass' => 'sticky right-0 z-20 bg-slate-50',
                        ])
                    </tr>
                </thead>
                    {{-- Вопросы автоаудита: видны только при нажатой кнопке «Автоаудит», и тогда
                         вместо задач. Это не задачи: у них нет таймера и статуса, поэтому строка
                         своя и живёт отдельно от tasks. Клик открывает окно, где можно объяснить
                         или заменить файл. --}}
                    <tbody x-show="auditRows.length > 0" class="divide-y divide-slate-100">
                        <tr class="bg-violet-50/70 text-violet-700">
                            <td colspan="8" class="px-4 py-2 text-xs font-semibold uppercase tracking-wider">
                                <span>Автоаудит: вопросы по вашим задачам</span>
                                <span class="opacity-70" x-text="'(' + auditRows.length + ')'"></span>
                            </td>
                        </tr>
                        <template x-for="q in auditRows" :key="q.uid">
                            <tr class="border-l-4 border-l-violet-400 bg-violet-50/30 hover:bg-violet-50/60 cursor-pointer"
                                @click="openAuditQuestion(q)">
                                <td class="px-4 py-3.5">
                                    <div class="w-2 h-2 rounded-full mx-auto bg-violet-500"></div>
                                </td>
                                <td class="px-4 py-3.5 min-w-[14rem] max-w-[22rem]">
                                    <div class="flex flex-wrap items-center gap-2 min-w-0">
                                        <span class="text-sm font-medium text-slate-800 break-words" x-text="auditTitle(q)"></span>
                                        <span x-show="q.rejection"
                                              class="inline-flex items-center px-1.5 py-0.5 rounded text-xs font-medium bg-rose-100 text-rose-700">ответ не принят</span>
                                        <span x-show="q.fix_failed"
                                              class="inline-flex items-center px-1.5 py-0.5 rounded text-xs font-medium bg-amber-100 text-amber-700">после замены не сходится</span>
                                        <span x-show="q.outdated"
                                              class="inline-flex items-center px-1.5 py-0.5 rounded text-xs font-medium bg-amber-100 text-amber-700">цифры изменились</span>
                                    </div>
                                </td>
                                <td class="px-4 py-3.5">
                                    <span class="text-sm text-slate-600" x-text="q.client_name"></span>
                                </td>
                                <td class="px-4 py-3.5" x-show="showTeam"></td>
                                <td class="px-4 py-3.5">
                                    <span class="inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium bg-violet-100 text-violet-700 w-fit">автоаудит</span>
                                </td>
                                <td class="px-4 py-3.5">
                                    <span class="text-sm text-slate-700" x-text="q.period_label"></span>
                                </td>
                                <td class="hidden xl:table-cell px-4 py-3.5 max-w-0 w-full">
                                    <div class="truncate text-sm text-slate-500" :title="q.reason" x-text="q.reason || '—'"></div>
                                </td>
                                <td class="px-4 py-3.5 whitespace-nowrap" x-show="!showTeam">
                                    <span class="text-sm text-slate-500" x-text="auditDays(q)"></span>
                                </td>
                                <td class="sticky right-0 z-10 px-4 py-3.5 text-right whitespace-nowrap bg-[#faf8ff]"
                                    style="box-shadow: -8px 0 8px -8px rgba(15, 23, 42, .10)">
                                    <button type="button" @click.stop="openAuditQuestion(q)"
                                            class="inline-flex items-center gap-1.5 px-3 py-1.5 bg-violet-600 text-white text-xs font-medium rounded-lg hover:bg-violet-700 transition-colors">
                                        Ответить
                                    </button>
                                </td>
                            </tr>
                        </template>
                    </tbody>

                    {{-- Группы: сверху то, что горит. Заголовки появляются, только когда есть
                         просрочка или задачи на сегодня — в спокойный день список остаётся плоским. --}}
                    <template x-for="group in groupedTasks" :key="group.key">
                        <tbody class="divide-y divide-slate-100">
                        <template x-if="group.label">
                            <tr :class="group.headClass">
                                {{-- Колонок всегда восемь: «Исполнитель» и «Время» меняют друг друга
                                     местами по тумблеру, обе разом на экране не бывают. --}}
                                <td colspan="8" class="px-4 py-2 text-xs font-semibold uppercase tracking-wider">
                                    <span x-text="group.label"></span>
                                    <span class="opacity-70" x-text="'(' + group.total + ')'"></span>
                                </td>
                            </tr>
                        </template>
                        <template x-for="({ task, idx }) in group.items" :key="task.uid">
                        <tr :class="{
                                'bg-emerald-50/30': task.status === 'completed',
                                'bg-sky-50/40': task.status === 'review',
                                'bg-rose-50/40': task.status === 'rework',
                                'border-l-4 border-l-red-400 bg-red-50/40': task.status !== 'completed' && urgency(task) === 'overdue',
                                'border-l-4 border-l-orange-400 bg-orange-50/30': task.status !== 'completed' && urgency(task) === 'today',
                                'border-l-4 border-l-amber-300 bg-amber-50/20': task.status !== 'completed' && urgency(task) === 'soon',
                                'border-l-4 border-l-violet-400 bg-violet-50/30': task.is_custom && task.status !== 'completed' && !urgency(task),
                                'hover:bg-slate-50/50': task.status !== 'completed' && !urgency(task) && !task.is_custom,
                            }"
                            {{-- Карточка задачи только у своих: у чужой строки на клиенте нет
                                 ни документов, ни подпунктов, ни времени, показывать в окне нечего. --}}
                            @dblclick="task.is_team || openTaskModal(idx)">

                            {{-- Статус-точка --}}
                            <td class="px-4 py-3.5">
                                <div class="w-2 h-2 rounded-full mx-auto"
                                     :class="{
                                         'bg-slate-300': task.status === 'pending',
                                         'bg-indigo-500 animate-pulse': task.status === 'running',
                                         'bg-amber-400': task.status === 'paused',
                                         'bg-sky-500': task.status === 'review',
                                         'bg-rose-500': task.status === 'rework',
                                         'bg-emerald-500': task.status === 'completed',
                                     }"></div>
                            </td>

                            {{-- Ширина ограничена намеренно: название без пробелов (один длинный
                                 «код» БП) переносить негде, и колонка раздувалась до 800 px, утаскивая
                                 таблицу вправо. break-words рвёт такое слово, flex-wrap уводит бейджи
                                 на вторую строку вместо растягивания колонки. --}}
                            <td class="px-4 py-3.5 min-w-[14rem] max-w-[22rem]">
                                <div class="flex flex-wrap items-center gap-2 min-w-0">
                                    <span class="text-sm font-medium cursor-pointer break-words"
                                          :class="task.status === 'completed' ? 'line-through text-slate-400' : 'text-slate-800'"
                                          x-text="task.name"></span>
                                    {{-- Подпункты: сколько отмечено из скольких, клик раскрывает их прямо в строке.
                                         Без значка о подпунктах узнавали, только открыв задачу. --}}
                                    <button type="button" x-show="(task.children || []).length > 0"
                                            @click.stop="toggleChildrenRow(task)" @dblclick.stop
                                            :title="childrenRowOpen(task) ? 'Свернуть подпункты' : 'Показать подпункты'"
                                            class="inline-flex items-center gap-1 px-1.5 py-0.5 rounded text-xs font-medium transition-colors"
                                            :class="childrenDoneCount(task) === (task.children || []).length
                                                ? 'bg-emerald-100 text-emerald-700'
                                                : 'bg-slate-100 text-slate-600 hover:bg-slate-200'">
                                        <svg class="w-3 h-3 transition-transform" :class="childrenRowOpen(task) ? 'rotate-90' : ''" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M9 5l7 7-7 7"/></svg>
                                        <span x-text="childrenDoneCount(task) + '/' + (task.children || []).length"></span>
                                    </button>
                                    <span x-show="task.branch_label"
                                          class="inline-flex items-center gap-0.5 px-1.5 py-0.5 rounded text-xs font-medium bg-purple-100 text-purple-700">
                                        <svg class="w-3 h-3" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 21V5a2 2 0 00-2-2H7a2 2 0 00-2 2v16m14 0h2m-2 0h-5m-9 0H3m2 0h5M9 7h1m-1 4h1m4-4h1m-1 4h1m-5 6h4"/></svg>
                                        <span x-text="task.branch_label"></span>
                                    </span>
                                    <span x-show="task.type === 'adhoc'"
                                          class="inline-flex items-center px-1.5 py-0.5 rounded text-xs font-medium bg-violet-100 text-violet-700">произвольная</span>
                                    <span x-show="task.status !== 'completed' && urgency(task) === 'overdue'"
                                          class="inline-flex items-center px-1.5 py-0.5 rounded text-xs font-medium bg-red-100 text-red-700">просрочена</span>
                                    <span x-show="task.status !== 'completed' && urgency(task) === 'today'"
                                          class="inline-flex items-center px-1.5 py-0.5 rounded text-xs font-medium bg-orange-100 text-orange-700">сегодня</span>
                                    <span x-show="task.status === 'review'"
                                          class="inline-flex items-center px-1.5 py-0.5 rounded text-xs font-medium bg-sky-100 text-sky-700">на проверке</span>
                                    {{-- Закрыта в обход документа/подпунктов; причина — в title и в модалке задачи --}}
                                    <span x-show="task.force_closed"
                                          class="inline-flex items-center px-1.5 py-0.5 rounded text-xs font-medium bg-amber-100 text-amber-700"
                                          :title="task.force_close_comment">принудительно</span>
                                    {{-- Задача бухгалтера, пришедшая главбуху на проверку (шаг 7.1) --}}
                                    <span x-show="task.review_for_head"
                                          class="inline-flex items-center gap-1 px-1.5 py-0.5 rounded text-xs font-medium bg-indigo-100 text-indigo-700">
                                        <svg class="w-3 h-3" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M16 7a4 4 0 11-8 0 4 4 0 018 0zM12 14a7 7 0 00-7 7h14a7 7 0 00-7-7z"/></svg>
                                        <span x-text="'бухгалтер: ' + (task.doer_name || '—')"></span>
                                    </span>
                                    <span x-show="task.status === 'rework'"
                                          class="inline-flex items-center px-1.5 py-0.5 rounded text-xs font-medium bg-rose-100 text-rose-700">на доработку</span>
                                    {{-- Задача появилась сама, после выполнения другой: без бейджа её
                                         происхождение выглядит как сбой. Родитель — в подсказке. --}}
                                    <span x-show="task.from_event"
                                          class="inline-flex items-center gap-1 px-1.5 py-0.5 rounded text-xs font-medium bg-violet-100 text-violet-700 whitespace-nowrap"
                                          :title="task.from_event_name ? ('после выполнения «' + task.from_event_name + '»') : 'создана после выполнения другой задачи'">
                                        <svg class="w-3 h-3" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 10V3L4 14h7v7l9-11h-7z"/></svg>
                                        <span>по событию</span>
                                    </span>
                                    {{-- Задачу завёл не сам исполнитель, а кто-то другой — видно, с кого спрос --}}
                                    <span x-show="task.assigned_by_name"
                                          class="inline-flex items-center gap-1 px-1.5 py-0.5 rounded text-xs font-medium bg-amber-50 text-amber-700 border border-amber-200">
                                        <svg class="w-3 h-3" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M16 7a4 4 0 11-8 0 4 4 0 018 0zM12 14a7 7 0 00-7 7h14a7 7 0 00-7-7z"/></svg>
                                        <span x-text="'поручил: ' + task.assigned_by_name"></span>
                                    </span>
                                </div>

                                {{-- Раскрытые подпункты: те же галочки, что в карточке задачи, и та же логика
                                     (документ, проверка). Чужие строки только показываем: отмечать их не нам. --}}
                                <div x-show="childrenRowOpen(task) && (task.children || []).length > 0"
                                     class="mt-2 pl-2 space-y-1 border-l border-slate-200" @dblclick.stop>
                                    <template x-for="(child, cidx) in (task.children || [])" :key="child.id">
                                        <label class="flex items-center gap-2 text-sm"
                                               :class="childLocked(task, child) ? 'opacity-60 cursor-not-allowed' : 'cursor-pointer'">
                                            <input type="checkbox"
                                                   :checked="child.status === 'completed'"
                                                   :disabled="child.loading || childLocked(task, child)"
                                                   @change="toggleChild(idx, cidx)"
                                                   class="w-3.5 h-3.5 text-indigo-600 border-slate-300 rounded focus:ring-indigo-500">
                                            <span class="break-words"
                                                  :class="child.status === 'completed' ? 'line-through text-slate-400' : 'text-slate-700'"
                                                  x-text="child.name"></span>
                                            <span x-show="child.status === 'review'" class="text-xs text-sky-600 font-medium">на проверке</span>
                                            <span x-show="child.status === 'rework'" class="text-xs text-rose-600 font-medium">на доработку</span>
                                        </label>
                                    </template>
                                </div>
                            </td>

                            <td class="px-4 py-3.5">
                                <span class="text-sm text-slate-600" x-text="task.client_name || '—'"></span>
                            </td>

                            {{-- Исполнитель: своё «Я» серым, чужое имя чёрным, чтобы чужая
                                 строка читалась с одного взгляда, без разглядывания. --}}
                            <td class="px-4 py-3.5" x-show="showTeam">
                                <span class="text-sm whitespace-nowrap"
                                      :class="task.is_team || task.doer_id ? 'text-slate-700 font-medium' : 'text-slate-400'"
                                      x-text="doerLabel(task)"></span>
                            </td>

                            <td class="px-4 py-3.5">
                                <div class="flex flex-col gap-0.5">
                                    <span x-show="task.periodicity"
                                          class="inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium bg-slate-100 text-slate-600 w-fit"
                                          x-text="task.periodicity"></span>
                                    <span x-show="task.due_date"
                                          class="text-xs font-medium w-fit"
                                          :class="{
                                              'text-red-600': urgency(task) === 'overdue',
                                              'text-orange-600': urgency(task) === 'today',
                                              'text-amber-600': urgency(task) === 'soon',
                                              'text-slate-500': !urgency(task),
                                          }"
                                          x-text="'до ' + fmtDue(task.due_date)"></span>
                                    <span x-show="!task.periodicity && !task.due_date" class="text-slate-300 text-sm">—</span>
                                </div>
                            </td>

                            <td class="px-4 py-3.5">
                                <span x-show="task.reporting_period" class="text-sm text-slate-700" x-text="task.reporting_period"></span>
                                <span x-show="!task.reporting_period" class="text-slate-300 text-sm">—</span>
                            </td>

                            <td class="hidden xl:table-cell px-4 py-3.5 max-w-0 w-full">
                                <div class="truncate text-sm"
                                     :class="task.employee_comment ? 'text-slate-600' : 'text-slate-300'"
                                     :title="task.employee_comment"
                                     x-text="task.employee_comment || '—'"></div>
                            </td>

                            <td class="px-4 py-3.5" x-show="!showTeam">
                                <span class="font-mono text-sm font-medium"
                                      :class="{
                                          'text-slate-300': task.status === 'pending',
                                          'text-indigo-600': task.status === 'running',
                                          'text-amber-500': task.status === 'paused',
                                          'text-sky-600': task.status === 'review',
                                          'text-rose-500': task.status === 'rework',
                                          'text-emerald-600': task.status === 'completed',
                                      }"
                                      x-text="formatTime(getElapsed(task))"></span>
                            </td>

                            {{-- Фон здесь непрозрачный: сквозь липкую ячейку не должны просвечивать
                                 уезжающие под неё колонки. Цвет берём из railTone() — это те же
                                 оттенки строки, но сплошные. --}}
                            <td class="sticky right-0 z-10 px-4 py-3.5 text-right whitespace-nowrap"
                                :class="railTone(task)"
                                style="box-shadow: -8px 0 8px -8px rgba(15, 23, 42, .10)"
                                @dblclick.stop>

                                {{-- Чужая задача: только стадия, без кнопок. Работать за
                                     бухгалтера нельзя, а приёмка приходит отдельной строкой,
                                     уже в своём списке, со своими «Принять» и «Вернуть». --}}
                                <span x-show="task.is_team" class="text-xs font-medium"
                                      :class="{
                                          'text-slate-400': task.status === 'pending',
                                          'text-indigo-600': task.status === 'running',
                                          'text-amber-600': task.status === 'paused',
                                          'text-rose-500': task.status === 'rework',
                                      }"
                                      x-text="stageLabel(task.status)"></span>

                                <span x-show="!task.is_team" class="inline-flex items-center gap-1.5">

                                {{-- Старт (pending) --}}
                                <button x-show="task.status === 'pending'"
                                        @click.prevent="askStart(idx)"
                                        :disabled="task.loading"
                                        class="inline-flex items-center gap-1.5 px-3 py-1.5 bg-indigo-600 text-white text-xs font-medium rounded-lg hover:bg-indigo-700 disabled:opacity-50 transition-colors">
                                    <svg class="w-3.5 h-3.5" fill="currentColor" viewBox="0 0 20 20"><path fill-rule="evenodd" d="M10 18a8 8 0 100-16 8 8 0 000 16zM9.555 7.168A1 1 0 008 8v4a1 1 0 001.555.832l3-2a1 1 0 000-1.664l-3-2z" clip-rule="evenodd"/></svg>
                                    Старт
                                </button>

                                {{-- Пауза + Стоп (running) --}}
                                <span x-show="task.status === 'running'" class="inline-flex items-center gap-1.5">
                                    <button @click.prevent="pauseTask(idx)"
                                            :disabled="task.loading"
                                            class="inline-flex items-center gap-1.5 px-3 py-1.5 bg-amber-50 text-amber-600 border border-amber-200 text-xs font-medium rounded-lg hover:bg-amber-100 disabled:opacity-50 transition-colors">
                                        <svg class="w-3.5 h-3.5" fill="currentColor" viewBox="0 0 20 20"><path fill-rule="evenodd" d="M18 10a8 8 0 11-16 0 8 8 0 0116 0zM7 8a1 1 0 012 0v4a1 1 0 11-2 0V8zm5-1a1 1 0 00-1 1v4a1 1 0 102 0V8a1 1 0 00-1-1z" clip-rule="evenodd"/></svg>
                                        Пауза
                                    </button>
                                    <button @click.prevent="completeTask(idx)"
                                            :disabled="task.loading"
                                            class="inline-flex items-center gap-1.5 px-3 py-1.5 bg-emerald-600 text-white text-xs font-medium rounded-lg hover:bg-emerald-700 disabled:opacity-50 transition-colors">
                                        <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M5 13l4 4L19 7"/></svg>
                                        Стоп
                                    </button>
                                </span>

                                {{-- Продолжить + Стоп (paused) --}}
                                <span x-show="task.status === 'paused'" class="inline-flex items-center gap-1.5">
                                    <button @click.prevent="resumeTask(idx)"
                                            :disabled="task.loading"
                                            class="inline-flex items-center gap-1.5 px-3 py-1.5 bg-indigo-50 text-indigo-600 border border-indigo-200 text-xs font-medium rounded-lg hover:bg-indigo-100 disabled:opacity-50 transition-colors">
                                        <svg class="w-3.5 h-3.5" fill="currentColor" viewBox="0 0 20 20"><path fill-rule="evenodd" d="M10 18a8 8 0 100-16 8 8 0 000 16zM9.555 7.168A1 1 0 008 8v4a1 1 0 001.555.832l3-2a1 1 0 000-1.664l-3-2z" clip-rule="evenodd"/></svg>
                                        Продолжить
                                    </button>
                                    <button @click.prevent="completeTask(idx)"
                                            :disabled="task.loading"
                                            class="inline-flex items-center gap-1.5 px-3 py-1.5 bg-emerald-600 text-white text-xs font-medium rounded-lg hover:bg-emerald-700 disabled:opacity-50 transition-colors">
                                        <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M5 13l4 4L19 7"/></svg>
                                        Стоп
                                    </button>
                                </span>

                                {{-- Продолжить + Стоп (rework) --}}
                                <span x-show="task.status === 'rework'" class="inline-flex items-center gap-1.5">
                                    <button @click.prevent="resumeTask(idx)"
                                            :disabled="task.loading"
                                            class="inline-flex items-center gap-1.5 px-3 py-1.5 bg-rose-50 text-rose-600 border border-rose-200 text-xs font-medium rounded-lg hover:bg-rose-100 disabled:opacity-50 transition-colors">
                                        <svg class="w-3.5 h-3.5" fill="currentColor" viewBox="0 0 20 20"><path fill-rule="evenodd" d="M10 18a8 8 0 100-16 8 8 0 000 16zM9.555 7.168A1 1 0 008 8v4a1 1 0 001.555.832l3-2a1 1 0 000-1.664l-3-2z" clip-rule="evenodd"/></svg>
                                        Продолжить
                                    </button>
                                    <button @click.prevent="completeTask(idx)"
                                            :disabled="task.loading"
                                            class="inline-flex items-center gap-1.5 px-3 py-1.5 bg-emerald-600 text-white text-xs font-medium rounded-lg hover:bg-emerald-700 disabled:opacity-50 transition-colors">
                                        <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M5 13l4 4L19 7"/></svg>
                                        Стоп
                                    </button>
                                </span>

                                {{-- На проверке (review) — собственная задача исполнителя: пассивная метка --}}
                                <span x-show="task.status === 'review' && !task.review_for_head" class="inline-flex items-center">
                                    <span class="text-xs text-sky-600 font-medium flex items-center gap-1">
                                        <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
                                        На проверке
                                    </span>
                                </span>

                                {{-- Проверка главбухом: принять / вернуть задачу бухгалтера (шаг 7.2) --}}
                                <span x-show="task.status === 'review' && task.review_for_head" class="inline-flex items-center gap-1.5">
                                    <button @click.prevent="approveReview(idx)"
                                            :disabled="task.loading"
                                            class="inline-flex items-center gap-1.5 px-3 py-1.5 bg-emerald-600 text-white text-xs font-medium rounded-lg hover:bg-emerald-700 disabled:opacity-50 transition-colors">
                                        <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M5 13l4 4L19 7"/></svg>
                                        Принять
                                    </button>
                                    <button @click.prevent="openReviewReject(idx)"
                                            :disabled="task.loading"
                                            class="inline-flex items-center gap-1.5 px-3 py-1.5 bg-rose-50 text-rose-600 border border-rose-200 text-xs font-medium rounded-lg hover:bg-rose-100 disabled:opacity-50 transition-colors">
                                        <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 10h10a5 5 0 015 5v2M3 10l4-4M3 10l4 4"/></svg>
                                        Вернуть
                                    </button>
                                </span>

                                {{-- Выполнено (completed) --}}
                                <span x-show="task.status === 'completed'" class="inline-flex items-center">
                                    <span class="text-xs text-emerald-600 font-medium flex items-center gap-1">
                                        <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M5 13l4 4L19 7"/></svg>
                                        Выполнено
                                    </span>
                                </span>

                                </span>
                            </td>
                        </tr>
                        </template>
                        </tbody>
                    </template>
            </table>

            {{-- Сентинел бесконечной прокрутки: догружает по 20 при приближении --}}
            <div x-ref="loadMore" x-show="!auditOnly && visibleLimit < visibleCount"
                 class="flex items-center justify-center gap-2 py-4 text-xs text-slate-400">
                <x-kubik-loader :size="16" />
                <span x-text="'Показано ' + Math.min(visibleLimit, visibleCount) + ' из ' + visibleCount"></span>
            </div>
        </div>

        {{-- ===== РЕЖИМ ЧЕКЛИСТ (матрица: строки — компании, столбцы — задачи; только для чтения) ===== --}}
        {{-- x-if (не x-show): матрица чеклиста тяжёлая (компании × столбцы × 5 x-if,
             геттер checklistData бежит по всем задачам). Строим только когда вкладка открыта. --}}
        <template x-if="viewMode === 'checklist'">
        <div>
            {{-- Легенда статусов --}}
            <div class="flex flex-wrap items-center gap-5 px-6 py-3 border-b border-slate-200 bg-slate-50/60 text-xs text-slate-500">
                <span class="inline-flex items-center gap-1.5">
                    <span class="inline-flex items-center justify-center w-5 h-5 rounded-full bg-emerald-100 text-emerald-600">
                        <svg class="w-3 h-3" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="3"><path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7"/></svg>
                    </span>
                    выполнено
                </span>
                <span class="inline-flex items-center gap-1.5">
                    <span class="inline-block w-2.5 h-2.5 rounded-full bg-sky-500"></span>
                    на проверке
                </span>
                <span class="inline-flex items-center gap-1.5">
                    <span class="inline-block w-2.5 h-2.5 rounded-full bg-amber-400"></span>
                    в процессе
                </span>
                <span class="inline-flex items-center gap-1.5">
                    <span class="inline-block w-2.5 h-2.5 rounded-full border border-slate-300"></span>
                    не начато
                </span>

                {{-- Фильтр столбцов — совместный (группа + период); рядом со статусами, чтобы был на виду --}}
                <div class="inline-flex items-center gap-2 pl-5 ml-1 border-l border-slate-200">
                    <span class="text-slate-400">Фильтр:</span>
                    <select x-model="checklistFilter.group"
                            class="px-2.5 py-1 text-xs text-slate-600 rounded-lg border border-slate-200 bg-white focus:outline-none focus:ring-2 focus:ring-indigo-500/20 focus:border-indigo-500/50">
                        <option value="">Все группы</option>
                        <template x-for="g in checklistGroups" :key="g">
                            <option :value="g" x-text="g"></option>
                        </template>
                    </select>
                    <select x-model="checklistFilter.period"
                            class="px-2.5 py-1 text-xs text-slate-600 rounded-lg border border-slate-200 bg-white focus:outline-none focus:ring-2 focus:ring-indigo-500/20 focus:border-indigo-500/50">
                        <option value="">Все периоды</option>
                        <template x-for="p in checklistPeriods" :key="p">
                            <option :value="p" x-text="p"></option>
                        </template>
                    </select>
                    <button type="button" x-show="checklistFilter.group || checklistFilter.period"
                            @click="checklistFilter.group = ''; checklistFilter.period = ''"
                            class="px-2 py-1 text-xs text-slate-400 hover:text-slate-600 transition-colors" title="Сбросить фильтр">✕</button>
                </div>
            </div>

            <div class="overflow-x-auto">
                <table class="min-w-full border-separate border-spacing-0 border-t border-l border-slate-200">
                    <thead>
                        {{-- Фон на строке: наклонный текст столбцов выходит за свою ячейку,
                             прозрачные th не перекрывают его соседними фонами. --}}
                        <tr class="bg-slate-100">
                            <th class="sticky left-0 z-20 bg-slate-100 px-4 py-3 text-left text-xs font-semibold text-slate-600 uppercase tracking-wider border-r border-b border-slate-200 w-px whitespace-nowrap align-bottom">Компания</th>
                            <template x-for="(col, ci) in checklistData.cols" :key="col.key">
                                {{-- Шапка с наклоном −45°: название лежит в наклонной «дорожке» между диагональными линиями --}}
                                <th class="relative border-b border-slate-200 p-0 align-bottom overflow-visible"
                                    :style="`height:${checklistData.headerHeight}px; width:36px;`">
                                    {{-- диагональная линия-разделитель слева --}}
                                    <div class="absolute bottom-0 left-0 bg-slate-200 pointer-events-none"
                                         :style="`height:1px; width:${Math.round(checklistData.headerHeight*1.414)}px; transform-origin:bottom left; transform:rotate(-45deg);`"></div>
                                    {{-- закрывающая линия справа у последнего столбца --}}
                                    <template x-if="ci === checklistData.cols.length - 1">
                                        <div class="absolute bottom-0 bg-slate-200 pointer-events-none"
                                             :style="`left:36px; height:1px; width:${Math.round(checklistData.headerHeight*1.414)}px; transform-origin:bottom left; transform:rotate(-45deg);`"></div>
                                    </template>
                                    {{-- название по центру дорожки (базовая линия посередине между диагоналями) --}}
                                    <span class="absolute bottom-0.5 left-1/2 text-[11px] font-semibold text-slate-600 whitespace-nowrap leading-none"
                                          style="transform-origin: bottom left; transform: rotate(-45deg);"
                                          x-text="col.label" :title="col.label"></span>
                                </th>
                            </template>
                            {{-- Распорка: забирает лишнюю ширину, чтобы «Компания» и столбцы не растягивались --}}
                            <th class="border-b border-slate-200" style="width:100%"></th>
                        </tr>
                    </thead>
                    <tbody>
                        <template x-for="company in checklistData.companies" :key="company.id">
                            <tr class="group">
                                <td class="sticky left-0 z-10 bg-white group-hover:bg-slate-50 px-4 py-3 text-sm font-medium text-slate-800 border-r border-b border-slate-200 whitespace-nowrap w-px" x-text="company.name"></td>
                                <template x-for="col in checklistData.cols" :key="col.key">
                                    <td class="px-2 py-3 text-center border-b border-slate-200 group-hover:bg-slate-50/50">
                                        <template x-if="(checklistData.cells[company.id] || {})[col.key] === 'done'">
                                            <span class="inline-flex items-center justify-center w-6 h-6 rounded-full bg-emerald-100 text-emerald-600" title="выполнено">
                                                <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="3"><path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7"/></svg>
                                            </span>
                                        </template>
                                        <template x-if="(checklistData.cells[company.id] || {})[col.key] === 'review'">
                                            <span class="inline-block w-2.5 h-2.5 rounded-full bg-sky-500" title="на проверке"></span>
                                        </template>
                                        <template x-if="(checklistData.cells[company.id] || {})[col.key] === 'progress'">
                                            <span class="inline-block w-2.5 h-2.5 rounded-full bg-amber-400" title="в процессе"></span>
                                        </template>
                                        <template x-if="(checklistData.cells[company.id] || {})[col.key] === 'none'">
                                            <span class="inline-block w-2.5 h-2.5 rounded-full border border-slate-300" title="не начато"></span>
                                        </template>
                                        <template x-if="!checklistData.cells[company.id] || !(col.key in checklistData.cells[company.id])">
                                            <span class="text-slate-200" title="нет такой задачи">·</span>
                                        </template>
                                    </td>
                                </template>
                                {{-- Распорка под шапочную: забирает лишнюю ширину строки --}}
                                <td class="border-b border-slate-200 group-hover:bg-slate-50/50" style="width:100%"></td>
                            </tr>
                        </template>
                    </tbody>
                </table>
            </div>
        </div>
        </template>

        {{-- ===== РЕЖИМ ВЫПОЛНЕННЫЕ (история за 90 дней, только чтение, пагинация по 20) ===== --}}
        <template x-if="viewMode === 'completed'">
        <div>
            <div class="px-6 py-3 border-b border-slate-100 flex items-center gap-2 text-sm text-slate-500 bg-slate-50/60">
                <svg class="w-4 h-4 flex-shrink-0 text-slate-400" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
                <span>История выполненных задач за последние <span class="font-semibold text-slate-700">{{ $completedDays }} дней</span></span>
                <span x-show="completed.length > 0" class="text-slate-400 hidden sm:inline">· двойной клик — детали</span>
            </div>
            <template x-if="!completedLoaded">
                <div class="px-6 py-10 flex flex-col items-center gap-3 text-center text-sm text-slate-400">
                    <x-kubik-loader :size="32" x-show="completedLoading" />
                    <span x-text="completedLoading ? 'Загружаю выполненные…' : 'Не удалось загрузить. Откройте вкладку ещё раз.'"></span>
                </div>
            </template>
            <template x-if="completedLoaded && completed.length === 0">
                <div class="px-6 py-10 text-center text-sm text-slate-400">За последние {{ $completedDays }} дней нет выполненных задач.</div>
            </template>
            {{-- Ничего не нашлось по фильтрам: отдельный текст, чтобы не читалось как «задач нет вообще» --}}
            <template x-if="completed.length > 0 && filteredCompleted.length === 0">
                <div class="px-6 py-10 text-center">
                    <p class="text-sm text-slate-400">Ничего не найдено среди выполненных за последние {{ $completedDays }} дней.</p>
                    <button type="button" @click="resetCompletedFilters()"
                            class="mt-2 text-sm text-indigo-600 hover:text-indigo-700 underline">Сбросить фильтры</button>
                </div>
            </template>
            <div class="divide-y divide-slate-100">
                <template x-for="c in completedPageItems" :key="c.id">
                    <div class="flex items-center gap-3 px-6 py-3 cursor-pointer hover:bg-slate-50/60 transition-colors" @dblclick="openCompleted(c)">
                        <span class="flex-shrink-0 w-8 h-8 inline-flex items-center justify-center rounded-full"
                              :class="c.handed_to_name ? 'bg-slate-100 text-slate-400' : 'bg-emerald-50 text-emerald-500'">
                            <svg x-show="!c.handed_to_name" class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"/></svg>
                            <svg x-show="c.handed_to_name" class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 7l5 5m0 0l-5 5m5-5H6"/></svg>
                        </span>
                        <div class="flex-1 min-w-0">
                            <div class="flex items-center gap-2 min-w-0">
                                <p class="text-sm font-medium text-slate-700 truncate" x-text="c.name"></p>
                                {{-- Передал задачу другому, успев поработать: работа не пропадает без следа --}}
                                <span x-show="c.handed_to_name"
                                      class="inline-flex items-center px-1.5 py-0.5 rounded text-xs font-medium bg-slate-100 text-slate-600 flex-shrink-0"
                                      x-text="'передана → ' + c.handed_to_name"></span>
                                <span x-show="c.force_closed"
                                      class="inline-flex items-center px-1.5 py-0.5 rounded text-xs font-medium bg-amber-100 text-amber-700 flex-shrink-0"
                                      :title="c.force_close_comment">закрыта принудительно</span>
                                {{-- Задача выполнена бухгалтером (этап 2): пометка исполнителя у главбуха --}}
                                <span x-show="c.doer_name"
                                      class="inline-flex items-center gap-1 px-1.5 py-0.5 rounded text-xs font-medium bg-indigo-100 text-indigo-700 flex-shrink-0">
                                    <svg class="w-3 h-3" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M16 7a4 4 0 11-8 0 4 4 0 018 0zM12 14a7 7 0 00-7 7h14a7 7 0 00-7-7z"/></svg>
                                    <span x-text="'бухгалтер: ' + c.doer_name"></span>
                                </span>
                            </div>
                            <p class="text-xs text-slate-400 truncate">
                                <span x-text="c.client_name"></span><span x-show="periodLabel(c)" class="text-slate-500 font-medium" x-text="' · ' + periodLabel(c)"></span>
                            </p>
                        </div>
                        {{-- Колонка «Комментарий»: причина принудительного закрытия + заметка сотрудника --}}
                        <div class="hidden sm:flex flex-1 min-w-0 items-center gap-1.5 text-slate-500">
                            <template x-if="c.force_close_comment">
                                <span class="inline-flex items-center gap-1.5 min-w-0">
                                    <svg class="w-3.5 h-3.5 flex-shrink-0 text-amber-600" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v3.75m-9.303 3.376c-.866 1.5.217 3.374 1.948 3.374h14.71c1.73 0 2.813-1.874 1.948-3.374L13.949 3.378c-.866-1.5-3.032-1.5-3.898 0L2.697 16.126zM12 15.75h.007v.008H12v-.008z"/></svg>
                                    <span class="text-sm text-amber-700 truncate" :title="c.force_close_comment" x-text="c.force_close_comment"></span>
                                </span>
                            </template>
                            <template x-if="c.employee_comment">
                                <span class="inline-flex items-center gap-1.5 min-w-0">
                                    <svg class="w-3.5 h-3.5 flex-shrink-0 text-slate-300" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M8 12h8m-8-4h8m-8 8h4m-9 4V6a2 2 0 012-2h12a2 2 0 012 2v8a2 2 0 01-2 2H9l-4 4z"/></svg>
                                    <span class="text-sm truncate" :title="c.employee_comment" x-text="c.employee_comment"></span>
                                </span>
                            </template>
                            <template x-if="!c.employee_comment && !c.force_close_comment">
                                <span class="text-xs text-slate-300 italic">без заметки</span>
                            </template>
                        </div>
                        {{-- Скрепка: сразу видно, есть ли документ, без открывания карточки.
                             Клик по ней — просмотр (один PDF или Excel) или карточка (несколько файлов). --}}
                        <span class="flex-shrink-0 w-9 flex justify-end">
                            <button type="button" x-show="docCount(c) > 0"
                                    @click.stop="openDocFromRow(c)"
                                    :title="docCount(c) === 1 ? 'Посмотреть документ' : 'Документов: ' + docCount(c)"
                                    class="inline-flex items-center gap-0.5 p-1 rounded-lg text-slate-400 hover:text-indigo-600 hover:bg-indigo-50 transition-colors">
                                <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15.172 7l-6.586 6.586a2 2 0 102.828 2.828l6.414-6.586a4 4 0 00-5.656-5.656l-6.415 6.585a6 6 0 108.486 8.486L20.5 13"/></svg>
                                <span x-show="docCount(c) > 1" class="text-xs font-medium" x-text="docCount(c)"></span>
                            </button>
                        </span>
                        <span class="text-xs text-slate-400 whitespace-nowrap" x-text="fmtCompleted(c.completed_at)"></span>
                    </div>
                </template>
            </div>

            {{-- Пагинация --}}
            <div x-show="completedTotalPages > 1" class="px-6 py-3 border-t border-slate-100 flex items-center justify-between gap-3">
                <span class="text-xs text-slate-400" x-text="'Страница ' + completedPage + ' из ' + completedTotalPages"></span>
                <div class="flex items-center gap-1">
                    <button type="button" @click="completedPage = Math.max(1, completedPage - 1)"
                            :disabled="completedPage <= 1"
                            class="px-3 py-1.5 rounded-lg text-xs font-medium text-slate-600 border border-slate-200 hover:bg-slate-50 disabled:opacity-40 disabled:hover:bg-transparent transition-colors">
                        Назад
                    </button>
                    <button type="button" @click="completedPage = Math.min(completedTotalPages, completedPage + 1)"
                            :disabled="completedPage >= completedTotalPages"
                            class="px-3 py-1.5 rounded-lg text-xs font-medium text-slate-600 border border-slate-200 hover:bg-slate-50 disabled:opacity-40 disabled:hover:bg-transparent transition-colors">
                        Вперёд
                    </button>
                </div>
            </div>
        </div>
        </template>

        {{-- ===== РЕЖИМ «Я ПОРУЧИЛ» ===== --}}
        {{-- Задачи, заведённые другим сотрудникам. Поручивший видит стадию работы, принимает
             её (если ставил галочку «с проверкой») и может отозвать, пока к ней не приступили. --}}
        <template x-if="viewMode === 'assigned'">
        <div>
            <div class="px-6 py-3 border-b border-slate-100 flex items-center gap-2 text-sm text-slate-500 bg-slate-50/60">
                <svg class="w-4 h-4 flex-shrink-0 text-slate-400" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
                <span>
                    Задачи, которые вы поручили другим сотрудникам.
                    Выполненные хранятся здесь <span x-text="assignedDoneDays"></span> дней, затем скрываются.
                </span>
            </div>
            <template x-if="assignedTasks.length === 0">
                <div class="px-6 py-10 text-center text-sm text-slate-400">Поручений нет.</div>
            </template>
            <div class="divide-y divide-slate-100">
                <template x-for="t in assignedTasks" :key="t.adhoc_id">
                    <div class="flex items-center gap-3 px-6 py-3" :class="t.status === 'completed' ? 'opacity-60' : ''">
                        {{-- Статус-иконка --}}
                        <span class="flex-shrink-0 w-8 h-8 inline-flex items-center justify-center rounded-full"
                              :class="{
                                  'bg-slate-100 text-slate-400':     t.status === 'pending' && !t.is_overdue,
                                  'bg-rose-50 text-rose-500':        t.is_overdue || t.status === 'rework',
                                  'bg-emerald-50 text-emerald-500':  t.status === 'running' || t.status === 'completed',
                                  'bg-amber-50 text-amber-500':      t.status === 'paused',
                                  'bg-sky-50 text-sky-500':          t.status === 'review',
                              }">
                            <svg x-show="t.status !== 'completed'" class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
                            <svg x-show="t.status === 'completed'" class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M5 13l4 4L19 7"/></svg>
                        </span>

                        <div class="flex-1 min-w-0">
                            <p class="text-sm font-medium text-slate-700" x-text="t.name"></p>
                            <p class="text-xs text-slate-400 truncate">
                                <span x-text="t.client_name || 'Без компании'"></span>
                                <span x-show="t.requires_document && t.status !== 'completed'"> · нужен документ</span>
                                <span x-show="t.employee_comment" x-text="' · ' + t.employee_comment"></span>
                            </p>
                        </div>

                        {{-- Исполнитель --}}
                        <span class="hidden sm:inline-flex items-center gap-1.5 text-xs text-slate-500 whitespace-nowrap">
                            <svg class="w-3.5 h-3.5 text-slate-300" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M16 7a4 4 0 11-8 0 4 4 0 018 0zM12 14a7 7 0 00-7 7h14a7 7 0 00-7-7z"/></svg>
                            <span x-text="t.doer_name || '—'"></span>
                        </span>

                        {{-- Срок --}}
                        <span class="text-xs whitespace-nowrap"
                              :class="t.is_overdue ? 'text-rose-500 font-medium' : 'text-slate-400'"
                              x-text="t.due_date ? 'до ' + fmtDue(t.due_date) : 'без срока'"></span>

                        {{-- Статус --}}
                        <span class="inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium whitespace-nowrap"
                              :class="t.is_overdue ? 'bg-rose-100 text-rose-700' : {
                                  'bg-slate-100 text-slate-500':     t.status === 'pending',
                                  'bg-emerald-100 text-emerald-700': t.status === 'running',
                                  'bg-amber-100 text-amber-700':     t.status === 'paused',
                                  'bg-sky-100 text-sky-700':         t.status === 'review',
                                  'bg-rose-100 text-rose-700':       t.status === 'rework',
                                  'bg-emerald-50 text-emerald-600':  t.status === 'completed',
                              }"
                              x-text="t.is_overdue
                                  ? 'Просрочена'
                                  : ({pending: 'Не начата', running: 'В работе', paused: 'Пауза', review: 'На проверке', rework: 'На доработке', completed: 'Выполнено'}[t.status] || t.status)"></span>

                        {{-- Действия --}}
                        <span class="inline-flex items-center gap-1.5">
                            {{-- Файла не будет, а задачу уже начали — её не закрыть и не отозвать.
                                 Требование ставил автор, он же его и снимает. --}}
                            <template x-if="t.requires_document && !['completed', 'review'].includes(t.status)">
                                <button @click.prevent="waiveAssignedDocument(t)" :disabled="t.loading"
                                        class="px-3 py-1.5 text-xs font-medium text-slate-500 border border-slate-200 rounded-lg hover:bg-slate-50 disabled:opacity-50 transition-colors">
                                    Документ не нужен
                                </button>
                            </template>
                            {{-- Проверка: принять / вернуть. Только у задач с галочкой «с проверкой» --}}
                            <template x-if="t.status === 'review'">
                                <span class="inline-flex items-center gap-1.5">
                                    <button @click.prevent="approveAssigned(t)"
                                            :disabled="t.loading"
                                            class="inline-flex items-center gap-1.5 px-3 py-1.5 bg-emerald-600 text-white text-xs font-medium rounded-lg hover:bg-emerald-700 disabled:opacity-50 transition-colors">
                                        <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M5 13l4 4L19 7"/></svg>
                                        Принять
                                    </button>
                                    <button @click.prevent="openAssignedReject(t)"
                                            :disabled="t.loading"
                                            class="inline-flex items-center gap-1.5 px-3 py-1.5 bg-rose-50 text-rose-600 border border-rose-200 text-xs font-medium rounded-lg hover:bg-rose-100 disabled:opacity-50 transition-colors">
                                        <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 10h10a5 5 0 015 5v2M3 10l4-4M3 10l4 4"/></svg>
                                        Вернуть
                                    </button>
                                </span>
                            </template>

                        </span>
                    </div>
                </template>
            </div>
        </div>
        </template>

    </div>

    {{-- ===== МОДАЛ СОЗДАНИЯ ЗАДАЧИ ===== --}}
    <div x-show="showCreateModal"
         x-transition:enter="ease-out duration-200"
         x-transition:enter-start="opacity-0"
         x-transition:enter-end="opacity-100"
         x-transition:leave="ease-in duration-150"
         x-transition:leave-start="opacity-100"
         x-transition:leave-end="opacity-0"
         class="fixed inset-0 z-50 flex items-center justify-center bg-black/40"
         @click.self="showCreateModal = false"
         style="display:none">
        {{-- max-h + прокрутка: описание из каталога бывает длинным, без этого форма
             вырастала за пределы экрана и кнопки сохранения уезжали из виду.
             Ширина под списки компаний: в узком окне названия обрезались. --}}
        <div class="bg-white rounded-2xl shadow-2xl w-full max-w-2xl mx-4 p-6 max-h-[90vh] overflow-y-auto">
            <div class="flex items-center justify-between mb-5">
                <h3 class="text-lg font-semibold text-slate-800">Добавить задачу</h3>
                <button @click="showCreateModal = false" class="text-slate-400 hover:text-slate-600 transition-colors">
                    <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/></svg>
                </button>
            </div>

            <div class="space-y-4">
                {{-- Источник задачи: из каталога (берём только название) или своя --}}
                <div>
                    <div class="inline-flex p-0.5 bg-slate-100 rounded-lg mb-3">
                        <button type="button" @click="newTask.source = 'custom'"
                                :class="newTask.source === 'custom' ? 'bg-white shadow-sm text-indigo-600' : 'text-slate-500 hover:text-slate-700'"
                                class="px-3 py-1.5 text-sm font-medium rounded-md transition-colors">Своя задача</button>
                        <button type="button" @click="newTask.source = 'catalog'"
                                :class="newTask.source === 'catalog' ? 'bg-white shadow-sm text-indigo-600' : 'text-slate-500 hover:text-slate-700'"
                                class="px-3 py-1.5 text-sm font-medium rounded-md transition-colors">Из каталога</button>
                    </div>

                    {{-- Из каталога: выбор услуги, переносим ТОЛЬКО название --}}
                    <div x-show="newTask.source === 'catalog'">
                        <label class="block text-sm font-medium text-slate-700 mb-1.5">Услуга из каталога</label>
                        {{-- Тот же поиск, что и по компаниям: в каталоге под две сотни БП. --}}
                        <div class="relative" @click.outside="closePicker('catalog')">
                            <input type="text"
                                   :value="picker.catalog.open ? picker.catalog.q : selectedServiceName"
                                   @focus="openPicker('catalog')"
                                   @click="openPicker('catalog')"
                                   @input="picker.catalog.q = $event.target.value; picker.catalog.open = true; picker.catalog.hi = 0"
                                   @keydown.arrow-down.prevent="movePicker('catalog', 1)"
                                   @keydown.arrow-up.prevent="movePicker('catalog', -1)"
                                   @keydown.enter.prevent="chooseHighlighted('catalog')"
                                   @keydown.escape.stop="closePicker('catalog')"
                                   :placeholder="selectedServiceName || 'Начните вводить название...'"
                                   class="block w-full px-3 py-2.5 pr-9 border border-slate-200 rounded-xl text-sm text-slate-700 placeholder-slate-400 focus:outline-none focus:ring-2 focus:ring-indigo-500/20 focus:border-indigo-500/50 bg-white">

                            <button type="button" x-show="newTask.service_id" @click="clearPick('catalog')"
                                    class="absolute inset-y-0 right-0 flex items-center pr-3 text-slate-400 hover:text-slate-600"
                                    title="Сбросить услугу" style="display:none">
                                <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/></svg>
                            </button>

                            <div x-show="picker.catalog.open" style="display:none"
                                 class="absolute z-10 mt-1 w-full bg-white border border-slate-200 rounded-xl shadow-lg max-h-56 overflow-y-auto">
                                <template x-if="catalogPickerOptions.rows.length === 0">
                                    <div class="px-3 py-2.5 text-sm text-slate-400">Ничего не найдено</div>
                                </template>
                                <template x-for="(svc, i) in catalogPickerOptions.rows" :key="svc.id">
                                    <button type="button" @click="pickService(svc)" @mouseenter="picker.catalog.hi = i"
                                            :class="i === picker.catalog.hi ? 'bg-indigo-50 text-indigo-700' : 'text-slate-700 hover:bg-slate-50'"
                                            class="flex w-full items-center gap-2 text-left px-3 py-2 text-sm">
                                        <span class="min-w-0 truncate" x-text="svc.name"></span>
                                        {{-- Сразу видно, что у БП свой срок в днях: дата подставится сама --}}
                                        <span x-show="svc.on_request && svc.deadline_days"
                                              class="ml-auto flex-shrink-0 inline-flex items-center px-1.5 py-0.5 rounded text-xs font-medium bg-indigo-50 text-indigo-600"
                                              x-text="svc.deadline_days + ' дн.'"></span>
                                    </button>
                                </template>
                                <template x-if="catalogPickerOptions.total > catalogPickerOptions.rows.length">
                                    <div class="px-3 py-2 text-xs text-slate-400 border-t border-slate-100">
                                        Показаны первые <span x-text="catalogPickerOptions.rows.length"></span> из <span x-text="catalogPickerOptions.total"></span> — уточните запрос
                                    </div>
                                </template>
                            </div>
                        </div>
                        <p class="text-xs text-slate-400 mt-1">Название, описание и подпункты возьмутся из услуги.</p>
                    </div>

                    {{-- Своя: произвольное название --}}
                    <div x-show="newTask.source === 'custom'">
                        <label class="block text-sm font-medium text-slate-700 mb-1.5">Название задачи</label>
                        <input type="text"
                               x-model="newTask.name"
                               placeholder="Например: Сверка с банком"
                               class="block w-full px-3 py-2.5 border border-slate-200 rounded-xl text-sm text-slate-700 placeholder-slate-400 focus:outline-none focus:ring-2 focus:ring-indigo-500/20 focus:border-indigo-500/50">
                    </div>
                </div>

                {{-- Описание. Своя задача — обычное поле; из каталога — текст услуги
                     только для чтения, а своё автор дописывает в «Уточнении». --}}
                <div x-show="newTask.source === 'custom'">
                    <label class="block text-sm font-medium text-slate-700 mb-1.5">
                        Описание <span class="text-slate-400 font-normal">(необязательно)</span>
                    </label>
                    <textarea x-model="newTask.description" rows="2"
                              placeholder="Детали задачи для сотрудника"
                              class="block w-full px-3 py-2.5 border border-slate-200 rounded-xl text-sm text-slate-700 placeholder-slate-400 focus:outline-none focus:ring-2 focus:ring-indigo-500/20 focus:border-indigo-500/50"></textarea>
                </div>

                <template x-if="newTask.source === 'catalog' && pickedService">
                    <div class="space-y-3">
                        {{-- Описание услуги: правится в каталоге, здесь только показывается --}}
                        <div>
                            <label class="block text-sm font-medium text-slate-700 mb-1.5">Описание из каталога</label>
                            {{-- Своя прокрутка у плашки: длинное описание не должно
                                 оттеснять поля формы, а длинное слово — распирать её вширь --}}
                            <div class="px-3 py-2.5 bg-slate-50 border border-slate-200 rounded-xl text-sm whitespace-pre-line break-words max-h-32 overflow-y-auto"
                                 :class="pickedService.description ? 'text-slate-600' : 'text-slate-400 italic'"
                                 x-text="pickedService.description || 'У этой услуги описание не заполнено'"></div>
                        </div>

                        {{-- Подпункты: сразу видно, что задачу не закрыть, пока их не отметят --}}
                        <template x-if="pickedService.items && pickedService.items.length > 0">
                            <div>
                                <label class="block text-sm font-medium text-slate-700 mb-1.5">
                                    Подпункты
                                    <span class="text-slate-400 font-normal" x-text="'(' + pickedService.items.length + ')'"></span>
                                </label>
                                <ul class="px-3 py-2.5 bg-slate-50 border border-slate-200 rounded-xl text-sm text-slate-600 space-y-1 max-h-40 overflow-y-auto">
                                    <template x-for="(item, i) in pickedService.items" :key="i">
                                        <li class="flex items-start gap-2">
                                            <span class="mt-1.5 w-1 h-1 rounded-full bg-slate-400 flex-shrink-0"></span>
                                            <span class="break-words min-w-0" x-text="item"></span>
                                        </li>
                                    </template>
                                </ul>
                                <p class="text-xs text-slate-400 mt-1">Задачу нельзя будет завершить, пока не отмечены все подпункты.</p>
                            </div>
                        </template>

                        {{-- Уточнение автора: описание из каталога общее, а деталь бывает разовой --}}
                        <div>
                            <label class="block text-sm font-medium text-slate-700 mb-1.5">
                                Уточнение <span class="text-slate-400 font-normal">(необязательно)</span>
                            </label>
                            <textarea x-model="newTask.clarification" rows="2"
                                      placeholder="Что важно именно в этот раз — период, срочность, нюанс"
                                      class="block w-full px-3 py-2.5 border border-slate-200 rounded-xl text-sm text-slate-700 placeholder-slate-400 focus:outline-none focus:ring-2 focus:ring-indigo-500/20 focus:border-indigo-500/50"></textarea>
                        </div>
                    </div>
                </template>

                <div class="grid sm:grid-cols-2 gap-4">
                    <div>
                        <label class="block text-sm font-medium text-slate-700 mb-1.5">Дата</label>
                        <input type="date"
                               x-model="newTask.due_date"
                               @input="dueDateTouched = true"
                               class="block w-40 px-3 py-2.5 border border-slate-200 rounded-xl text-sm text-slate-700 focus:outline-none focus:ring-2 focus:ring-indigo-500/20 focus:border-indigo-500/50">
                    </div>
                    {{-- Документ (необязательно) --}}
                    <div>
                        <label class="block text-sm font-medium text-slate-700 mb-1.5">
                            Документ <span class="text-slate-400 font-normal">(необязательно)</span>
                        </label>
                        <div class="flex items-center gap-2">
                            <label class="inline-flex items-center gap-1.5 px-3 py-2 bg-slate-100 text-slate-600 text-sm font-medium rounded-xl hover:bg-slate-200 cursor-pointer transition-colors">
                                <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15.172 7l-6.586 6.586a2 2 0 102.828 2.828l6.414-6.586a4 4 0 00-5.656-5.656l-6.415 6.585a6 6 0 108.486 8.486L20.5 13"/></svg>
                                <span x-text="newTaskFileName ? 'Заменить файл' : 'Выбрать файл'"></span>
                                <input type="file" class="hidden" @change="selectCreateDocument($event)">
                            </label>
                            <span x-show="newTaskFileName" class="text-sm text-slate-600 truncate max-w-[180px]" x-text="newTaskFileName"></span>
                        </div>
                    </div>
                </div>
                {{-- БП «по запросу»: дата подставлена по сроку из каталога. Показываем всем,
                     кто заводит задачу, чтобы правка даты была осознанной. --}}
                <template x-if="onRequestDays">
                    <p class="text-xs text-indigo-600 flex items-start gap-1.5">
                        <svg class="w-3.5 h-3.5 mt-0.5 flex-shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
                        <span x-text="'Срок по каталогу: ' + onRequestDays + ' дн. Дата подставлена автоматически, её можно изменить.'"></span>
                    </p>
                </template>
                {{-- Кому — двумя способами. «По сотрудникам»: выбрали людей, под каждым
                     отметили его компании. «По компаниям»: отметили компании, каждая уходит
                     своему ответственному (или другому связанному с ней сотруднику).
                     Выбор в режимах хранится отдельно, создаётся по открытому. --}}
                <div class="flex items-center justify-between gap-3">
                    <span class="text-sm font-medium text-slate-700">Кому</span>
                    <div class="inline-flex p-0.5 bg-slate-100 rounded-lg">
                        <button type="button" @click="newTask.mode = 'employees'"
                                :class="newTask.mode === 'employees' ? 'bg-white shadow-sm text-indigo-600' : 'text-slate-500 hover:text-slate-700'"
                                class="px-3 py-1.5 text-sm font-medium rounded-md transition-colors">По сотрудникам</button>
                        <button type="button" @click="newTask.mode = 'companies'"
                                :class="newTask.mode === 'companies' ? 'bg-white shadow-sm text-indigo-600' : 'text-slate-500 hover:text-slate-700'"
                                class="px-3 py-1.5 text-sm font-medium rounded-md transition-colors">По компаниям</button>
                    </div>
                </div>

                <div x-show="newTask.mode === 'employees'" class="space-y-4">
                <div>
                    <div x-show="newTask.employee_ids.length" class="flex flex-wrap gap-1.5 mb-2">
                        <template x-for="id in newTask.employee_ids" :key="id">
                            <span class="inline-flex items-center gap-1 pl-2.5 pr-1 py-1 rounded-lg bg-indigo-50 text-indigo-700 text-sm">
                                <span x-text="employeeName(id)"></span>
                                <button type="button" @click="removeAssignee(id)" class="p-0.5 rounded-md hover:bg-indigo-100" title="Убрать">
                                    <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/></svg>
                                </button>
                            </span>
                        </template>
                    </div>
                    <div class="relative" @click.outside="closePicker('employee')">
                        <input type="text"
                               :value="picker.employee.q"
                               @focus="openPicker('employee')"
                               @click="openPicker('employee')"
                               @input="picker.employee.q = $event.target.value; picker.employee.open = true; picker.employee.hi = 0"
                               @keydown.arrow-down.prevent="movePicker('employee', 1)"
                               @keydown.arrow-up.prevent="movePicker('employee', -1)"
                               @keydown.enter.prevent="chooseHighlighted('employee')"
                               @keydown.escape.stop="closePicker('employee')"
                               placeholder="Добавить сотрудника..."
                               class="block w-full px-3 py-2.5 border border-slate-200 rounded-xl text-sm text-slate-700 placeholder-slate-400 focus:outline-none focus:ring-2 focus:ring-indigo-500/20 focus:border-indigo-500/50 bg-white">
                        <div x-show="picker.employee.open" style="display:none"
                             class="absolute z-10 mt-1 w-full bg-white border border-slate-200 rounded-xl shadow-lg max-h-56 overflow-y-auto">
                            <template x-if="assigneePickerOptions.rows.length === 0">
                                <div class="px-3 py-2.5 text-sm text-slate-400">Ничего не найдено</div>
                            </template>
                            <template x-for="(emp, i) in assigneePickerOptions.rows" :key="emp.id">
                                <button type="button" @click="pickAssignee(emp)" @mouseenter="picker.employee.hi = i"
                                        :class="i === picker.employee.hi ? 'bg-indigo-50 text-indigo-700' : 'text-slate-700 hover:bg-slate-50'"
                                        class="block w-full text-left px-3 py-2 text-sm" x-text="emp.name"></button>
                            </template>
                        </div>
                    </div>
                </div>

                {{-- Компании — только после выбора сотрудника и только его: где он
                     ответственный, в команде или исполнитель БП. По чужой поручить нельзя. --}}
                <template x-if="newTask.employee_ids.length">
                    <div>
                        <label class="block text-sm font-medium text-slate-700 mb-1.5">
                            По каким компаниям <span class="text-slate-400 font-normal">(необязательно)</span>
                        </label>
                        <div class="space-y-2">
                            <template x-for="id in newTask.employee_ids" :key="id">
                                <div class="border border-slate-200 rounded-xl">
                                    <div class="flex items-center gap-2 px-3 py-2">
                                        <button type="button" @click="toggleAssigneeOpen(id)" class="flex-1 min-w-0 flex items-center gap-1.5 text-left text-sm">
                                            <svg class="w-3.5 h-3.5 text-slate-400 flex-shrink-0 transition-transform" :class="isAssigneeOpen(id) ? 'rotate-90' : ''" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7"/></svg>
                                            <span class="font-medium text-slate-700 truncate" x-text="employeeName(id)"></span>
                                            <span class="text-xs text-slate-400 flex-shrink-0" x-text="assigneeClientsLabel(id)"></span>
                                        </button>
                                        <template x-if="clientsOfAssignee(id).length">
                                            <div class="flex gap-1 text-xs flex-shrink-0">
                                                <button type="button" @click="setAssigneeClients(id, true)" class="px-2 py-1 rounded-md text-indigo-600 hover:bg-indigo-50">Все</button>
                                                <button type="button" @click="setAssigneeClients(id, false)" class="px-2 py-1 rounded-md text-slate-500 hover:bg-slate-100">Никого</button>
                                            </div>
                                        </template>
                                    </div>
                                    <div x-show="isAssigneeOpen(id)" class="border-t border-slate-100 px-3 py-2">
                                        <template x-if="!clientsOfAssignee(id).length">
                                            <p class="text-xs text-slate-400">За сотрудником нет компаний. Будет одна задача без компании.</p>
                                        </template>
                                        <template x-if="clientsOfAssignee(id).length > 8">
                                            <input type="text"
                                                   :value="assigneeSearch[id] || ''"
                                                   @input="setAssigneeSearch(id, $event.target.value)"
                                                   placeholder="Поиск по компаниям сотрудника"
                                                   class="block w-full px-3 py-1.5 mb-2 border border-slate-200 rounded-lg text-sm text-slate-700 placeholder-slate-400 focus:outline-none focus:ring-2 focus:ring-indigo-500/20 focus:border-indigo-500/50">
                                        </template>
                                        <div class="max-h-64 overflow-y-auto space-y-0.5">
                                            <template x-for="c in filteredClientsOfAssignee(id)" :key="c.id">
                                                <label class="flex items-center gap-2 px-1 py-1.5 rounded-md hover:bg-slate-50 text-sm text-slate-700 cursor-pointer">
                                                    <input type="checkbox" :checked="isClientChosen(id, c.id)" @change="toggleClientChosen(id, c.id)"
                                                           class="rounded border-slate-300 text-indigo-600 flex-shrink-0">
                                                    <span class="truncate" x-text="c.name"></span>
                                                </label>
                                            </template>
                                            <template x-if="clientsOfAssignee(id).length && !filteredClientsOfAssignee(id).length">
                                                <p class="text-xs text-slate-400 px-1">Ничего не найдено</p>
                                            </template>
                                        </div>
                                    </div>
                                </div>
                            </template>
                        </div>
                    </div>
                </template>

                {{-- Одна компания отмечена у двоих — по ней будет две задачи. Иногда так и
                     задумано («оба сверьте свою часть»), поэтому не запрещаем, а говорим. --}}
                <template x-if="sharedChosenClients.length">
                    <div class="flex items-start justify-between gap-3 px-3 py-2.5 rounded-xl bg-amber-50 border border-amber-200 text-sm text-amber-800">
                        <span x-text="sharedChosenText"></span>
                        <button type="button" @click="keepSharedAtFirst()"
                                class="flex-shrink-0 px-2 py-1 rounded-md text-amber-700 font-medium hover:bg-amber-100 hover:text-amber-900">Оставить у одного</button>
                    </div>
                </template>
                </div>

                {{-- По компаниям: каждая отмеченная компания — одна задача одному исполнителю.
                     По умолчанию ответственному; выбрать можно только связанных с компанией. --}}
                <div x-show="newTask.mode === 'companies'" style="display:none" class="space-y-3">
                    <div class="flex flex-wrap items-center gap-3">
                        <input type="text" x-model="companySearch"
                               placeholder="Поиск по компаниям"
                               class="flex-1 min-w-0 px-3 py-2.5 border border-slate-200 rounded-xl text-sm text-slate-700 placeholder-slate-400 focus:outline-none focus:ring-2 focus:ring-indigo-500/20 focus:border-indigo-500/50">
                        <label class="inline-flex items-center gap-2 text-sm text-slate-600 cursor-pointer">
                            <input type="checkbox" x-model="companyOnlyChosen" class="rounded border-slate-300 text-indigo-600">
                            только выбранные
                        </label>
                        <div class="flex gap-1 text-sm">
                            <button type="button" @click="pickAllCompanies()" class="px-2 py-1 rounded-md text-indigo-600 hover:bg-indigo-50">Все</button>
                            <button type="button" @click="clearCompanies()" class="px-2 py-1 rounded-md text-slate-500 hover:bg-slate-100">Никого</button>
                        </div>
                    </div>

                    <template x-if="pickedCompanyCount">
                        <div class="flex items-center gap-2 text-sm text-slate-600">
                            <span>Поручить всем:</span>
                            <select x-model="bulkPerformer" @change="applyBulkPerformer()"
                                    class="w-56 px-2 py-1.5 border border-slate-200 rounded-lg text-sm text-slate-700 bg-white focus:outline-none focus:ring-2 focus:ring-indigo-500/20 focus:border-indigo-500/50">
                                <option value="">ответственному</option>
                                <template x-for="eid in bulkPerformerOptions" :key="eid">
                                    <option :value="eid" x-text="employeeName(eid)"></option>
                                </template>
                            </select>
                        </div>
                    </template>

                    <div class="border border-slate-200 rounded-xl max-h-80 overflow-y-auto divide-y divide-slate-100">
                        <template x-for="c in companyRows.rows" :key="c.id">
                            <div class="flex items-center gap-3 px-3 py-2 text-sm hover:bg-slate-50">
                                <input type="checkbox" :checked="isCompanyPicked(c.id)" :disabled="!performersOf(c.id).length"
                                       @change="toggleCompany(c)"
                                       class="rounded border-slate-300 text-indigo-600 flex-shrink-0 disabled:opacity-50">
                                <span class="flex-1 min-w-0 truncate cursor-pointer" @click="toggleCompany(c)"
                                      :class="performersOf(c.id).length ? 'text-slate-700' : 'text-slate-400'" x-text="c.name"></span>
                                <template x-if="!performersOf(c.id).length">
                                    <span class="text-xs text-slate-400 flex-shrink-0">некому поручить</span>
                                </template>
                                <template x-if="isCompanyPicked(c.id)">
                                    <select @change="setCompanyPerformer(c.id, $event.target.value)"
                                            class="w-72 flex-shrink-0 px-2 py-1.5 border border-slate-200 rounded-lg text-sm text-slate-700 bg-white focus:outline-none focus:ring-2 focus:ring-indigo-500/20 focus:border-indigo-500/50">
                                        <template x-for="eid in performersOf(c.id)" :key="eid">
                                            <option :value="eid" :selected="String(eid) === String(newTask.companyPicks[c.id])" x-text="performerLabel(c, eid)"></option>
                                        </template>
                                    </select>
                                </template>
                            </div>
                        </template>
                        <template x-if="!companyRows.rows.length">
                            <div class="px-3 py-2.5 text-sm text-slate-400" x-text="companyOnlyChosen ? 'Пока ничего не выбрано' : 'Ничего не найдено'"></div>
                        </template>
                        <template x-if="companyRows.total > companyRows.rows.length">
                            <div class="px-3 py-2 text-xs text-slate-400">
                                Показаны первые <span x-text="companyRows.rows.length"></span> из <span x-text="companyRows.total"></span>, уточните поиск
                            </div>
                        </template>
                    </div>
                </div>

                {{-- Документ для закрытия — как у БП «С документом». У задачи из каталога
                     тумблер выставлен по каталогу, но его можно переключить. Файл, приложенный
                     в этой форме, не в счёт: это материал к задаче, а не её результат. --}}
                <div class="flex items-center justify-between gap-3">
                    <span class="text-sm text-slate-700">
                        Документ обязателен для закрытия
                        <span class="block text-xs text-slate-400">Без файла от исполнителя задачу не завершить. Снять требование сможете вы</span>
                    </span>
                    <button type="button" @click="newTask.requires_document = !newTask.requires_document"
                            class="flex-shrink-0 w-11 h-6 rounded-full relative transition-colors duration-200"
                            :class="newTask.requires_document ? 'bg-indigo-600' : 'bg-slate-200'">
                        <span class="absolute top-0.5 left-0.5 w-5 h-5 bg-white rounded-full shadow transition-transform duration-200"
                              :style="newTask.requires_document ? 'transform: translateX(20px)' : ''"></span>
                    </button>
                </div>

                {{-- На проверку — тогл как в попапе БП. Только для своей задачи: поручение
                     сотрудник сдаёт автору всегда, выбирать тут нечего. --}}
                <template x-if="assigneesIncludeMe">
                    <div class="flex items-center justify-between gap-3">
                        <span class="text-sm text-slate-700">
                            Отправлять на проверку после выполнения
                            <span x-show="assigneesIncludeOthers" class="block text-xs text-slate-400">Только для вашей задачи</span>
                        </span>
                        <button type="button" @click="newTask.requires_review = !newTask.requires_review"
                                class="flex-shrink-0 w-11 h-6 rounded-full relative transition-colors duration-200"
                                :class="newTask.requires_review ? 'bg-indigo-600' : 'bg-slate-200'">
                            <span class="absolute top-0.5 left-0.5 w-5 h-5 bg-white rounded-full shadow transition-transform duration-200"
                                  :style="newTask.requires_review ? 'transform: translateX(20px)' : ''"></span>
                        </button>
                    </div>
                </template>
                <template x-if="assigneesIncludeOthers">
                    <div class="flex items-start gap-2 px-3 py-2.5 rounded-xl bg-slate-50 border border-slate-200 text-sm text-slate-500">
                        <svg class="w-4 h-4 mt-0.5 flex-shrink-0 text-slate-400" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
                        <span>Выполнив задачу, сотрудник сдаёт её вам: она придёт на вкладку «Я поручил» со статусом «На проверке». Закроется, когда вы нажмёте «Принять».</span>
                    </div>
                </template>

                {{-- Сколько задач получится и у кого: пачку видно до нажатия, а не после. --}}
                <template x-if="batchTaskCount > 1">
                    <p class="text-sm" :class="batchTaskCount > maxBatchTasks ? 'text-red-600' : 'text-slate-600'" x-text="batchSummary"></p>
                </template>
                <p class="text-xs text-slate-400 flex items-center gap-1">
                    <span class="inline-block w-2 h-2 rounded-full bg-violet-500"></span>
                    Произвольная задача — не попадает в смету, напоминает назначенному сотруднику.
                </p>

                <div x-show="createError" class="px-3 py-2 bg-red-50 rounded-lg text-sm text-red-600" x-text="createError"></div>
            </div>

            <div class="flex gap-3 mt-6">
                <button @click="showCreateModal = false"
                        class="flex-1 py-2.5 px-4 border border-slate-200 text-slate-600 text-sm font-medium rounded-xl hover:bg-slate-50 transition-colors">
                    Отмена
                </button>
                <button @click="createTask()"
                        :disabled="creating || batchTaskCount > maxBatchTasks"
                        class="flex-1 py-2.5 px-4 bg-indigo-600 text-white text-sm font-medium rounded-xl hover:bg-indigo-700 disabled:opacity-60 transition-colors flex items-center justify-center gap-2">
                    <x-kubik-loader :size="16" x-show="creating" class="kubik-loader-white" />
                    <span x-text="creating ? 'Создание...' : createButtonLabel"></span>
                </button>
            </div>
        </div>
    </div>

    {{-- ===== МОДАЛ ПОДТВЕРЖДЕНИЯ СТАРТА ===== --}}
    <div x-show="startConfirm.show"
         x-transition:enter="ease-out duration-200"
         x-transition:enter-start="opacity-0"
         x-transition:enter-end="opacity-100"
         x-transition:leave="ease-in duration-150"
         x-transition:leave-start="opacity-100"
         x-transition:leave-end="opacity-0"
         class="fixed inset-0 z-[60] flex items-center justify-center bg-black/40"
         @click.self="startConfirm = { show: false, idx: null }"
         @keydown.escape.window="startConfirm = { show: false, idx: null }"
         style="display:none">
        <div class="bg-white rounded-2xl shadow-2xl w-full max-w-sm mx-4 p-6">
            <div class="flex items-start gap-4">
                <div class="flex-shrink-0 w-11 h-11 rounded-full bg-indigo-100 flex items-center justify-center">
                    <svg class="w-5 h-5 text-indigo-600" fill="currentColor" viewBox="0 0 20 20"><path fill-rule="evenodd" d="M10 18a8 8 0 100-16 8 8 0 000 16zM9.555 7.168A1 1 0 008 8v4a1 1 0 001.555.832l3-2a1 1 0 000-1.664l-3-2z" clip-rule="evenodd"/></svg>
                </div>
                <div class="flex-1 min-w-0">
                    <h3 class="text-base font-semibold text-slate-800">Начать выполнение задачи?</h3>
                    <p class="mt-1 text-sm text-slate-500">Запустится отсчёт времени по задаче.</p>
                </div>
            </div>
            <div class="flex gap-3 mt-6">
                <button @click="startConfirm = { show: false, idx: null }"
                        class="flex-1 py-2.5 px-4 border border-slate-200 text-slate-600 text-sm font-medium rounded-xl hover:bg-slate-50 transition-colors">
                    Отмена
                </button>
                <button @click="confirmStart()"
                        class="flex-1 py-2.5 px-4 bg-indigo-600 text-white text-sm font-medium rounded-xl hover:bg-indigo-700 transition-colors">
                    Начать
                </button>
            </div>
        </div>
    </div>

    {{-- ===== МОДАЛ: ВЕРНУТЬ ЗАДАЧУ НА ДОРАБОТКУ (проверка главбухом, шаг 7.2) ===== --}}
    <div x-show="reviewReject.show"
         x-transition:enter="ease-out duration-200"
         x-transition:enter-start="opacity-0"
         x-transition:enter-end="opacity-100"
         x-transition:leave="ease-in duration-150"
         x-transition:leave-start="opacity-100"
         x-transition:leave-end="opacity-0"
         class="fixed inset-0 z-[60] flex items-center justify-center bg-black/40"
         @click.self="reviewReject = { show: false, idx: null, comment: '' }"
         @keydown.escape.window="reviewReject = { show: false, idx: null, comment: '' }"
         style="display:none">
        <div class="bg-white rounded-2xl shadow-2xl w-full max-w-md mx-4 p-6">
            <div class="flex items-start gap-4">
                <div class="flex-shrink-0 w-11 h-11 rounded-full bg-rose-100 flex items-center justify-center">
                    <svg class="w-5 h-5 text-rose-600" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 10h10a5 5 0 015 5v2M3 10l4-4M3 10l4 4"/></svg>
                </div>
                <div class="flex-1 min-w-0">
                    <h3 class="text-base font-semibold text-slate-800">Вернуть на доработку</h3>
                    <p class="mt-1 text-sm text-slate-500">Задача вернётся бухгалтеру со статусом «на доработку». Напишите, что нужно исправить.</p>
                </div>
            </div>
            <textarea x-model="reviewReject.comment"
                      rows="3"
                      placeholder="Что исправить…"
                      class="mt-4 w-full rounded-xl border border-slate-200 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-rose-200 focus:border-rose-300"></textarea>
            <div class="flex gap-3 mt-5">
                <button @click="reviewReject = { show: false, idx: null, comment: '' }"
                        class="flex-1 py-2.5 px-4 border border-slate-200 text-slate-600 text-sm font-medium rounded-xl hover:bg-slate-50 transition-colors">
                    Отмена
                </button>
                <button @click="confirmReviewReject()"
                        :disabled="!reviewReject.comment.trim()"
                        class="flex-1 py-2.5 px-4 bg-rose-600 text-white text-sm font-medium rounded-xl hover:bg-rose-700 disabled:opacity-50 transition-colors">
                    Вернуть
                </button>
            </div>
        </div>
    </div>

    {{-- ===== МОДАЛ ВОЗВРАТА ПОРУЧЕНИЯ (вкладка «Я поручил») ===== --}}
    <div x-show="assignedReject.show"
         x-transition:enter="ease-out duration-200"
         x-transition:enter-start="opacity-0"
         x-transition:enter-end="opacity-100"
         x-transition:leave="ease-in duration-150"
         x-transition:leave-start="opacity-100"
         x-transition:leave-end="opacity-0"
         class="fixed inset-0 z-[60] flex items-center justify-center bg-black/40"
         @click.self="assignedReject = { show: false, task: null, comment: '' }"
         @keydown.escape.window="assignedReject = { show: false, task: null, comment: '' }"
         style="display:none">
        <div class="bg-white rounded-2xl shadow-2xl w-full max-w-md mx-4 p-6">
            <div class="flex items-start gap-4">
                <div class="flex-shrink-0 w-11 h-11 rounded-full bg-rose-100 flex items-center justify-center">
                    <svg class="w-5 h-5 text-rose-600" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 10h10a5 5 0 015 5v2M3 10l4-4M3 10l4 4"/></svg>
                </div>
                <div class="flex-1 min-w-0">
                    <h3 class="text-base font-semibold text-slate-800">Вернуть на доработку</h3>
                    <p class="mt-1 text-sm text-slate-500">
                        Задача вернётся исполнителю
                        <span class="font-medium text-slate-700" x-text="assignedReject.task?.doer_name || ''"></span>
                        со статусом «на доработку». Напишите, что нужно исправить.
                    </p>
                </div>
            </div>
            <textarea x-model="assignedReject.comment"
                      rows="3"
                      placeholder="Что исправить…"
                      class="mt-4 w-full rounded-xl border border-slate-200 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-rose-200 focus:border-rose-300"></textarea>
            <div class="flex gap-3 mt-5">
                <button @click="assignedReject = { show: false, task: null, comment: '' }"
                        class="flex-1 py-2.5 px-4 border border-slate-200 text-slate-600 text-sm font-medium rounded-xl hover:bg-slate-50 transition-colors">
                    Отмена
                </button>
                <button @click="confirmAssignedReject()"
                        :disabled="!assignedReject.comment.trim()"
                        class="flex-1 py-2.5 px-4 bg-rose-600 text-white text-sm font-medium rounded-xl hover:bg-rose-700 disabled:opacity-50 transition-colors">
                    Вернуть
                </button>
            </div>
        </div>
    </div>

    {{-- ===== МОДАЛ ПРЕДУПРЕЖДЕНИЯ: НУЖЕН ДОКУМЕНТ ===== --}}
    <div x-show="docRequiredModal.show"
         x-transition:enter="ease-out duration-200"
         x-transition:enter-start="opacity-0"
         x-transition:enter-end="opacity-100"
         x-transition:leave="ease-in duration-150"
         x-transition:leave-start="opacity-100"
         x-transition:leave-end="opacity-0"
         class="fixed inset-0 z-[60] flex items-center justify-center bg-black/40"
         @click.self="docRequiredModal = { show: false, taskIdx: null }"
         @keydown.escape.window="docRequiredModal = { show: false, taskIdx: null }"
         style="display:none">
        <div class="bg-white rounded-2xl shadow-2xl w-full max-w-sm mx-4 p-6">
            <div class="flex items-start gap-4">
                <div class="flex-shrink-0 w-11 h-11 rounded-full bg-amber-100 flex items-center justify-center">
                    <svg class="w-5 h-5 text-amber-600" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v3.75m9-.75a9 9 0 11-18 0 9 9 0 0118 0zm-9 3.75h.008v.008H12v-.008z"/></svg>
                </div>
                <div class="flex-1 min-w-0">
                    <h3 class="text-base font-semibold text-slate-800">Нужно прикрепить документ</h3>
                    <p class="mt-1 text-sm text-slate-500"
                       x-text="docRequiredModal.taskIdx !== null && tasks[docRequiredModal.taskIdx]?.type === 'adhoc'
                           ? 'Автор задачи попросил приложить документ. Откройте задачу и прикрепите файл, после этого можно будет завершить. Файл, приложенный автором при создании, не в счёт.'
                           : 'Для этого БП правило закрытия — «с документом». Откройте задачу и прикрепите файл, после этого можно будет завершить.'"></p>
                </div>
            </div>
            <div class="flex gap-3 mt-6">
                <button @click="docRequiredModal = { show: false, taskIdx: null }"
                        class="flex-1 py-2.5 px-4 border border-slate-200 text-slate-600 text-sm font-medium rounded-xl hover:bg-slate-50 transition-colors">
                    Понятно
                </button>
                <button @click="openTaskModal(docRequiredModal.taskIdx); docRequiredModal = { show: false, taskIdx: null }"
                        class="flex-1 py-2.5 px-4 bg-indigo-600 text-white text-sm font-medium rounded-xl hover:bg-indigo-700 transition-colors">
                    Открыть задачу
                </button>
            </div>
        </div>
    </div>

    {{-- ===== МОДАЛ ПРЕДУПРЕЖДЕНИЯ: НУЖНО ОТМЕТИТЬ ПОДПУНКТЫ ===== --}}
    <div x-show="checklistRequiredModal.show"
         x-transition:enter="ease-out duration-200"
         x-transition:enter-start="opacity-0"
         x-transition:enter-end="opacity-100"
         x-transition:leave="ease-in duration-150"
         x-transition:leave-start="opacity-100"
         x-transition:leave-end="opacity-0"
         class="fixed inset-0 z-[60] flex items-center justify-center bg-black/40"
         @click.self="checklistRequiredModal = { show: false, taskIdx: null }"
         @keydown.escape.window="checklistRequiredModal = { show: false, taskIdx: null }"
         style="display:none">
        <div class="bg-white rounded-2xl shadow-2xl w-full max-w-sm mx-4 p-6">
            <div class="flex items-start gap-4">
                <div class="flex-shrink-0 w-11 h-11 rounded-full bg-amber-100 flex items-center justify-center">
                    <svg class="w-5 h-5 text-amber-600" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
                </div>
                <div class="flex-1 min-w-0">
                    <h3 class="text-base font-semibold text-slate-800">Сначала отметьте подпункты</h3>
                    <p class="mt-1 text-sm text-slate-500">У этой задачи есть подпункты — отметьте все галочки, прежде чем завершить задачу.</p>
                </div>
            </div>
            <div class="flex gap-3 mt-6">
                <button @click="checklistRequiredModal = { show: false, taskIdx: null }"
                        class="flex-1 py-2.5 px-4 border border-slate-200 text-slate-600 text-sm font-medium rounded-xl hover:bg-slate-50 transition-colors">
                    Понятно
                </button>
                <button @click="openTaskModal(checklistRequiredModal.taskIdx); checklistRequiredModal = { show: false, taskIdx: null }"
                        class="flex-1 py-2.5 px-4 bg-indigo-600 text-white text-sm font-medium rounded-xl hover:bg-indigo-700 transition-colors">
                    Открыть подпункты
                </button>
            </div>
        </div>
    </div>

    {{-- ===== МОДАЛ: ПРИНУДИТЕЛЬНОЕ ЗАКРЫТИЕ (без документа и подпунктов, причина обязательна) ===== --}}
    <div x-show="forceCloseModal.show"
         x-transition:enter="ease-out duration-200"
         x-transition:enter-start="opacity-0"
         x-transition:enter-end="opacity-100"
         x-transition:leave="ease-in duration-150"
         x-transition:leave-start="opacity-100"
         x-transition:leave-end="opacity-0"
         class="fixed inset-0 z-[60] flex items-center justify-center bg-black/40"
         @click.self="closeForceClose()"
         @keydown.escape.window="closeForceClose()"
         style="display:none">
        <div class="bg-white rounded-2xl shadow-2xl w-full max-w-sm mx-4 p-6">
            <div class="flex items-start gap-4">
                <div class="flex-shrink-0 w-11 h-11 rounded-full bg-amber-100 flex items-center justify-center">
                    <svg class="w-5 h-5 text-amber-600" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v3.75m-9.303 3.376c-.866 1.5.217 3.374 1.948 3.374h14.71c1.73 0 2.813-1.874 1.948-3.374L13.949 3.378c-.866-1.5-3.032-1.5-3.898 0L2.697 16.126zM12 15.75h.007v.008H12v-.008z"/></svg>
                </div>
                <div class="flex-1 min-w-0">
                    <h3 class="text-base font-semibold text-slate-800">Принудительное закрытие</h3>
                    <p class="mt-1 text-sm text-slate-500">Задача закроется без документа и без отметки подпунктов. Если по БП положена проверка — задача уйдёт на проверку как обычно. В выполненных она будет помечена как закрытая принудительно.</p>
                </div>
            </div>
            <div class="mt-4">
                {{-- Выбор обязателен и без пункта по умолчанию: по нему автоаудит решает, считать
                     ли документ нулевым, а первый пункт по привычке жали бы не глядя. --}}
                <label class="block text-xs font-semibold text-slate-400 uppercase tracking-wider mb-1">Почему без документа</label>
                <div class="space-y-1.5 mb-3">
                    @foreach (\App\Models\BuhTaskLog::FORCE_REASONS as $reason => [$reasonLabel])
                        <label class="flex items-start gap-2 text-sm text-slate-700 cursor-pointer">
                            <input type="radio" value="{{ $reason }}" x-model="forceCloseModal.reason"
                                   class="mt-0.5 text-amber-600 focus:ring-amber-400">
                            <span>{{ $reasonLabel }}</span>
                        </label>
                    @endforeach
                </div>
                <label class="block text-xs font-semibold text-slate-400 uppercase tracking-wider mb-1"
                       x-text="forceCloseModal.reason === '{{ \App\Models\BuhTaskLog::FORCE_OTHER }}' ? 'Комментарий (обязательно)' : 'Комментарий'"></label>
                <textarea x-model="forceCloseModal.comment" rows="3"
                          placeholder="Что стоит знать проверяющему"
                          class="w-full text-sm border border-slate-200 rounded-xl px-3 py-2 focus:outline-none focus:ring-2 focus:ring-amber-400 focus:border-transparent resize-none"></textarea>
                <p x-show="forceCloseModal.error" class="mt-1 text-xs text-rose-500" x-text="forceCloseModal.error"></p>
            </div>
            <div class="flex gap-3 mt-5">
                <button @click="closeForceClose()"
                        class="flex-1 py-2.5 px-4 border border-slate-200 text-slate-600 text-sm font-medium rounded-xl hover:bg-slate-50 transition-colors">
                    Отмена
                </button>
                <button @click="submitForceClose()" :disabled="forceCloseModal.saving"
                        class="flex-1 py-2.5 px-4 bg-amber-600 text-white text-sm font-medium rounded-xl hover:bg-amber-700 disabled:opacity-50 transition-colors">
                    Закрыть задачу
                </button>
            </div>
        </div>
    </div>

    {{-- ===== ВОПРОС АВТОАУДИТА ===== --}}
    {{-- Что нашла проверка и два ответа: объяснить руководителю или заменить файл. Задача при
         замене файла остаётся закрытой, дата выполнения не меняется. --}}
    <div x-show="auditModal.show"
         x-transition:enter="ease-out duration-200"
         x-transition:enter-start="opacity-0"
         x-transition:enter-end="opacity-100"
         class="fixed inset-0 z-[55] flex items-center justify-center bg-black/40 p-4"
         @click.self="closeAuditQuestion()"
         @keydown.escape.window="auditModal.show && closeAuditQuestion()"
         style="display:none">
        <template x-if="auditModal.q">
            <div class="bg-white rounded-2xl shadow-2xl w-full max-w-lg max-h-full overflow-y-auto">
                <div class="px-6 pt-5 pb-4 border-b border-slate-100">
                    <div class="flex items-start justify-between gap-4">
                        <div class="min-w-0">
                            <p class="text-xs font-semibold text-violet-600 uppercase tracking-wider">Вопрос автоаудита</p>
                            <h3 class="mt-1 text-base font-semibold text-slate-800" x-text="auditModal.q.client_name + ', ' + auditModal.q.period_label"></h3>
                            <template x-for="(rule, i) in auditModal.q.rules" :key="rule">
                                <p class="text-sm text-slate-500 cursor-help" :title="auditModal.q.rule_hints?.[i] ?? ''" x-text="rule"></p>
                            </template>
                        </div>
                        <button type="button" @click="closeAuditQuestion()" title="Закрыть"
                                class="flex-shrink-0 p-1.5 rounded-lg text-slate-400 hover:text-slate-600 hover:bg-slate-100 transition-colors">
                            <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/></svg>
                        </button>
                    </div>
                </div>

                <div class="px-6 py-4 space-y-3 text-sm">
                    <div class="flex items-center gap-2 flex-wrap">
                        <span class="inline-block px-2 py-0.5 rounded-full text-xs font-semibold bg-red-50 text-red-700" x-text="auditModal.q.outcome_label"></span>
                        <span class="text-slate-400" x-text="auditDays(auditModal.q)"></span>
                    </div>

                    <template x-if="auditModal.q.difference !== null">
                        <div class="grid grid-cols-3 gap-2 rounded-xl bg-slate-50 px-3 py-2">
                            <div><p class="text-xs text-slate-400" x-text="auditModal.q.left_label"></p><p class="font-medium text-slate-700" x-text="auditMoney(auditModal.q.left_value)"></p></div>
                            <div><p class="text-xs text-slate-400" x-text="auditRightLabel(auditModal.q)"></p><p class="font-medium text-slate-700" x-text="auditMoney(auditModal.q.right_value)"></p></div>
                            <div><p class="text-xs text-slate-400">Разница</p><p class="font-semibold text-red-600" x-text="auditMoney(auditModal.q.difference)"></p></div>
                        </div>
                    </template>

                    {{-- Что случилось и что делать, простыми словами. Причина от проверки ниже мелко: в ней подробности. --}}
                    <div :class="auditModal.q.outcome === 'mismatch' ? 'bg-rose-50 text-rose-800' : 'bg-amber-50 text-amber-800'"
                         class="rounded-xl px-3 py-2" x-text="auditHeadline(auditModal.q)"></div>
                    <p x-show="auditModal.q.reason && !(auditModal.q.sheet_only && auditModal.q.outcome === 'mismatch')" class="text-xs text-slate-400" x-text="auditModal.q.reason"></p>

                    {{-- Документы по видам. У филиальных отчётов строка на каждый филиал и их сумма:
                         ОСВ одна на компанию, с ней сверяется сумма филиалов. Кнопка у каждого файла
                         своя, чтобы замена одной формы не трогала форму другого филиала. --}}
                    <div class="space-y-2">
                        <template x-for="group in auditGroups(auditModal.q)" :key="group.label">
                            <div class="rounded-xl border border-slate-100 overflow-hidden">
                                <div class="flex items-center justify-between gap-2 px-3 py-1.5 bg-slate-50">
                                    <span class="text-xs font-semibold text-slate-500 uppercase tracking-wider" x-text="group.label"></span>
                                    <span class="text-xs text-slate-400" x-text="group.caption"></span>
                                </div>
                                <template x-for="(src, i) in group.rows" :key="i">
                                    <div class="flex items-center gap-2 px-3 py-2 border-t border-slate-100 first:border-t-0 text-xs">
                                        <span x-show="src.branch"
                                              class="flex-shrink-0 inline-flex items-center px-1.5 py-0.5 rounded text-xs font-medium bg-purple-100 text-purple-700"
                                              x-text="src.branch"></span>
                                        <div class="min-w-0 flex-1">
                                            <template x-if="src.url">
                                                <a :href="docTabUrl(src)" @click="openDocFromLink($event, src)" target="_blank"
                                                   class="text-indigo-600 hover:underline break-words" x-text="src.name"></a>
                                            </template>
                                            {{-- Файл после проверки заменили: старого нет, даём то, что лежит в задаче сейчас. --}}
                                            <template x-if="src.replaced">
                                                <span>
                                                    <span class="text-slate-400 line-through" x-text="src.name"></span>
                                                    <span class="text-slate-500" x-text="src.current.length ? 'заменён:' : '(удалён)'"></span>
                                                    <template x-for="(doc, j) in src.current" :key="j">
                                                        <a :href="docTabUrl(doc)" @click="openDocFromLink($event, doc)" target="_blank"
                                                           class="text-indigo-600 hover:underline" x-text="doc.name"></a>
                                                    </template>
                                                </span>
                                            </template>
                                            <span x-show="!src.url && !src.replaced && !src.note" class="font-medium text-amber-700">Файла пока нет</span>
                                            {{-- Филиал есть в смете, но документа в сверке нет: задачи не было или она в работе. --}}
                                            <span x-show="src.note" class="font-medium text-slate-500" x-text="src.note"></span>
                                            {{-- Файл лежит в задаче пропущенного месяца, но ведомостью за него не прочитался. --}}
                                            <p x-show="src.gap && src.reason" class="text-rose-600" x-text="src.reason"></p>
                                            <p x-show="src.employee" class="text-slate-400" x-text="src.employee"></p>
                                        </div>
                                        <span x-show="src.value !== null" class="flex-shrink-0 font-medium text-slate-700 tabular-nums" x-text="auditMoney(src.value)"></span>
                                        <button type="button" x-show="src.action" @click="auditPick(src)"
                                                :class="src.action === 'attach' ? 'bg-indigo-600 text-white hover:bg-indigo-700' : 'border border-indigo-200 text-indigo-600 hover:bg-indigo-50'"
                                                class="flex-shrink-0 px-2.5 py-1 rounded-lg text-xs font-medium transition-colors"
                                                x-text="src.action === 'attach' ? 'Приложить' : 'Заменить'"></button>
                                    </div>
                                </template>
                                <div x-show="group.sum !== null" class="flex items-center justify-between gap-2 px-3 py-2 border-t border-slate-100 bg-slate-50 text-xs">
                                    <span class="font-medium text-slate-600">Сумма филиалов</span>
                                    <span class="font-semibold text-slate-700 tabular-nums" x-text="auditMoney(group.sum)"></span>
                                </div>
                            </div>
                        </template>
                    </div>

                    <div x-show="auditModal.q.fix_failed" class="rounded-xl bg-amber-50 px-3 py-2 text-amber-800">
                        Файл заменили, но после проверки всё ещё не сходится.
                    </div>
                    <div x-show="auditModal.q.outdated" class="rounded-xl bg-amber-50 px-3 py-2 text-amber-800">
                        После вашего объяснения цифры изменились. Объясните ещё раз или замените файл.
                    </div>

                    <template x-if="auditModal.q.rejection">
                        <div class="rounded-xl bg-rose-50 px-3 py-2">
                            <p class="text-xs text-rose-500" x-text="'Ответ не принят, ' + auditModal.q.rejection.author + ', ' + auditModal.q.rejection.date"></p>
                            <p class="text-rose-800 whitespace-pre-line" x-text="auditModal.q.rejection.body"></p>
                        </div>
                    </template>
                </div>

                <div class="px-6 pb-5">
                    <div x-show="auditModal.mode === 'explain'">
                        <p class="mb-2 text-xs text-slate-500" x-text="auditAnswerHint(auditModal.q)"></p>
                        <label class="block text-xs font-semibold text-slate-400 uppercase tracking-wider mb-1"
                               x-text="auditModal.q.outcome === 'mismatch' ? 'Откуда разница' : 'Ваш ответ'"></label>
                        <textarea x-model="auditModal.body" rows="3" maxlength="2000"
                                  :placeholder="auditModal.q.outcome === 'mismatch' ? 'Например: часть суммы прошла уже в следующем месяце' : 'Например: отчёт сдали на бумаге, файла не будет'"
                                  class="w-full text-sm border border-slate-200 rounded-xl px-3 py-2 focus:outline-none focus:ring-2 focus:ring-indigo-500/20 focus:border-indigo-500 resize-none"></textarea>
                        <p class="mt-1 text-xs text-slate-400">Руководитель прочитает ответ и решит, принять его или нет. <a href="{{ route('docs.section', 'auto-audit') }}" target="_blank" class="text-indigo-600 hover:underline">Как отвечать на вопросы</a></p>
                    </div>

                    <div x-show="auditModal.mode === 'fix'" class="space-y-2">
                        <p class="text-sm text-slate-700" x-text="auditFixTitle()"></p>
                        <input type="file" x-ref="auditFile" accept=".pdf,.xls,.xlsx"
                               class="block w-full text-sm text-slate-600 file:mr-3 file:px-3 file:py-1.5 file:rounded-lg file:border-0 file:bg-slate-100 file:text-slate-700 file:text-sm">
                        <p class="text-xs text-slate-400">Задача останется закрытой, дата выполнения не изменится. Новый файл система проверит при следующей проверке.</p>
                    </div>

                    <p x-show="auditModal.error" class="mt-2 text-xs text-rose-500" x-text="auditModal.error"></p>

                    <div class="flex gap-3 mt-4">
                        <button type="button" @click="auditModal.mode === 'fix' ? auditCancelFix() : closeAuditQuestion()"
                                class="flex-1 py-2.5 px-4 border border-slate-200 text-slate-600 text-sm font-medium rounded-xl hover:bg-slate-50 transition-colors"
                                x-text="auditModal.mode === 'fix' ? 'Назад' : 'Отмена'"></button>
                        <button type="button" @click="submitAuditQuestion()" :disabled="auditModal.saving"
                                class="flex-1 py-2.5 px-4 bg-indigo-600 text-white text-sm font-medium rounded-xl hover:bg-indigo-700 disabled:opacity-50 transition-colors"
                                x-text="auditModal.mode === 'fix' ? 'Загрузить' : 'Отправить руководителю'"></button>
                    </div>
                </div>
            </div>
        </template>
    </div>

    {{-- ===== МОДАЛ ЗАДАЧИ (описание + чек-лист подпунктов) ===== --}}
    <div x-show="taskModalIdx !== null"
         x-transition:enter="ease-out duration-200"
         x-transition:enter-start="opacity-0"
         x-transition:enter-end="opacity-100"
         x-transition:leave="ease-in duration-150"
         x-transition:leave-start="opacity-100"
         x-transition:leave-end="opacity-0"
         class="fixed inset-0 z-50 flex items-center justify-center bg-black/40 px-4"
         @click.self="closeTaskModal()"
         {{-- Escape закрывает сначала просмотрщик документа, и только потом карточку задачи --}}
         @keydown.escape.window="docViewer.show ? closeDocViewer() : closeTaskModal()"
         style="display:none">
        <template x-if="taskModalIdx !== null">
            <div class="bg-white rounded-2xl shadow-2xl w-full max-w-lg mx-4 p-6 max-h-[85vh] overflow-y-auto">
                <div class="flex items-start justify-between gap-4">
                    <h3 class="text-base font-semibold text-slate-800">
                        <span x-text="tasks[taskModalIdx].name"></span>
                        <span x-show="tasks[taskModalIdx].branch_label"
                              class="ml-1 inline-flex items-center gap-0.5 px-1.5 py-0.5 rounded text-xs font-medium bg-purple-100 text-purple-700 align-middle">
                            <svg class="w-3 h-3" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 21V5a2 2 0 00-2-2H7a2 2 0 00-2 2v16m14 0h2m-2 0h-5m-9 0H3m2 0h5M9 7h1m-1 4h1m4-4h1m-1 4h1m-5 6h4"/></svg>
                            <span x-text="tasks[taskModalIdx].branch_label"></span>
                        </span>
                    </h3>
                    <button @click="closeTaskModal()" class="text-slate-300 hover:text-slate-500 transition-colors flex-shrink-0">
                        <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/></svg>
                    </button>
                </div>
                <p class="text-sm text-slate-500 mt-0.5" x-text="tasks[taskModalIdx].client_name || '—'"></p>

                {{-- Откуда взялась задача, которую никто не заводил руками --}}
                <div x-show="tasks[taskModalIdx].from_event"
                     class="mt-3 flex items-start gap-2 px-3 py-2 rounded-lg bg-violet-50 border border-violet-200 text-xs text-violet-700">
                    <svg class="w-4 h-4 mt-0.5 flex-shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 10V3L4 14h7v7l9-11h-7z"/></svg>
                    <span>
                        Создана по событию: после того, как выполнена задача
                        «<span x-text="tasks[taskModalIdx].from_event_name || '—'"></span>».
                    </span>
                </div>

                {{-- До вас: задачу передали, а прежний исполнитель успел поработать. Его время
                     остаётся за ним, здесь видно, сколько уже вложено в задачу. --}}
                <div x-show="(tasks[taskModalIdx].handed_before || []).length > 0"
                     class="mt-3 flex items-start gap-2 px-3 py-2 rounded-lg bg-slate-50 border border-slate-200 text-xs text-slate-600">
                    <svg class="w-4 h-4 mt-0.5 flex-shrink-0 text-slate-400" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
                    <span x-text="handedBeforeLabel(tasks[taskModalIdx])"></span>
                </div>

                {{-- Таймер + управление (Старт/Пауза/Стоп) — те же действия, что и в строке таблицы --}}
                <div class="mt-4 flex items-center justify-between gap-3 bg-slate-50 rounded-xl px-4 py-3">
                    <div class="flex items-center gap-2.5">
                        <span class="w-2.5 h-2.5 rounded-full flex-shrink-0"
                              :class="{
                                  'bg-slate-300': tasks[taskModalIdx].status === 'pending',
                                  'bg-indigo-500 animate-pulse': tasks[taskModalIdx].status === 'running',
                                  'bg-amber-400': tasks[taskModalIdx].status === 'paused',
                                  'bg-sky-500': tasks[taskModalIdx].status === 'review',
                                  'bg-rose-500': tasks[taskModalIdx].status === 'rework',
                                  'bg-emerald-500': tasks[taskModalIdx].status === 'completed',
                              }"></span>
                        <span class="font-mono text-lg font-semibold tracking-tight"
                              :class="{
                                  'text-slate-300': tasks[taskModalIdx].status === 'pending',
                                  'text-indigo-600': tasks[taskModalIdx].status === 'running',
                                  'text-amber-500': tasks[taskModalIdx].status === 'paused',
                                  'text-sky-600': tasks[taskModalIdx].status === 'review',
                                  'text-rose-500': tasks[taskModalIdx].status === 'rework',
                                  'text-emerald-600': tasks[taskModalIdx].status === 'completed',
                              }"
                              x-text="formatTime(getElapsed(tasks[taskModalIdx]))"></span>
                    </div>

                    <div class="flex-shrink-0">
                        {{-- Старт (pending) --}}
                        <button x-show="tasks[taskModalIdx].status === 'pending'"
                                @click.prevent="askStart(taskModalIdx)"
                                :disabled="tasks[taskModalIdx].loading"
                                class="inline-flex items-center gap-1.5 px-3 py-1.5 bg-indigo-600 text-white text-xs font-medium rounded-lg hover:bg-indigo-700 disabled:opacity-50 transition-colors">
                            <svg class="w-3.5 h-3.5" fill="currentColor" viewBox="0 0 20 20"><path fill-rule="evenodd" d="M10 18a8 8 0 100-16 8 8 0 000 16zM9.555 7.168A1 1 0 008 8v4a1 1 0 001.555.832l3-2a1 1 0 000-1.664l-3-2z" clip-rule="evenodd"/></svg>
                            Старт
                        </button>

                        {{-- Пауза + Стоп (running) --}}
                        <span x-show="tasks[taskModalIdx].status === 'running'" class="inline-flex items-center gap-1.5">
                            <button @click.prevent="pauseTask(taskModalIdx)"
                                    :disabled="tasks[taskModalIdx].loading"
                                    class="inline-flex items-center gap-1.5 px-3 py-1.5 bg-amber-50 text-amber-600 border border-amber-200 text-xs font-medium rounded-lg hover:bg-amber-100 disabled:opacity-50 transition-colors">
                                <svg class="w-3.5 h-3.5" fill="currentColor" viewBox="0 0 20 20"><path fill-rule="evenodd" d="M18 10a8 8 0 11-16 0 8 8 0 0116 0zM7 8a1 1 0 012 0v4a1 1 0 11-2 0V8zm5-1a1 1 0 00-1 1v4a1 1 0 102 0V8a1 1 0 00-1-1z" clip-rule="evenodd"/></svg>
                                Пауза
                            </button>
                            <button @click.prevent="completeTask(taskModalIdx)"
                                    :disabled="tasks[taskModalIdx].loading"
                                    class="inline-flex items-center gap-1.5 px-3 py-1.5 bg-emerald-600 text-white text-xs font-medium rounded-lg hover:bg-emerald-700 disabled:opacity-50 transition-colors">
                                <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M5 13l4 4L19 7"/></svg>
                                Стоп
                            </button>
                        </span>

                        {{-- Продолжить + Стоп (paused) --}}
                        <span x-show="tasks[taskModalIdx].status === 'paused'" class="inline-flex items-center gap-1.5">
                            <button @click.prevent="resumeTask(taskModalIdx)"
                                    :disabled="tasks[taskModalIdx].loading"
                                    class="inline-flex items-center gap-1.5 px-3 py-1.5 bg-indigo-50 text-indigo-600 border border-indigo-200 text-xs font-medium rounded-lg hover:bg-indigo-100 disabled:opacity-50 transition-colors">
                                <svg class="w-3.5 h-3.5" fill="currentColor" viewBox="0 0 20 20"><path fill-rule="evenodd" d="M10 18a8 8 0 100-16 8 8 0 000 16zM9.555 7.168A1 1 0 008 8v4a1 1 0 001.555.832l3-2a1 1 0 000-1.664l-3-2z" clip-rule="evenodd"/></svg>
                                Продолжить
                            </button>
                            <button @click.prevent="completeTask(taskModalIdx)"
                                    :disabled="tasks[taskModalIdx].loading"
                                    class="inline-flex items-center gap-1.5 px-3 py-1.5 bg-emerald-600 text-white text-xs font-medium rounded-lg hover:bg-emerald-700 disabled:opacity-50 transition-colors">
                                <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M5 13l4 4L19 7"/></svg>
                                Стоп
                            </button>
                        </span>

                        {{-- Продолжить + Стоп (rework) --}}
                        <span x-show="tasks[taskModalIdx].status === 'rework'" class="inline-flex items-center gap-1.5">
                            <button @click.prevent="resumeTask(taskModalIdx)"
                                    :disabled="tasks[taskModalIdx].loading"
                                    class="inline-flex items-center gap-1.5 px-3 py-1.5 bg-rose-50 text-rose-600 border border-rose-200 text-xs font-medium rounded-lg hover:bg-rose-100 disabled:opacity-50 transition-colors">
                                <svg class="w-3.5 h-3.5" fill="currentColor" viewBox="0 0 20 20"><path fill-rule="evenodd" d="M10 18a8 8 0 100-16 8 8 0 000 16zM9.555 7.168A1 1 0 008 8v4a1 1 0 001.555.832l3-2a1 1 0 000-1.664l-3-2z" clip-rule="evenodd"/></svg>
                                Продолжить
                            </button>
                            <button @click.prevent="completeTask(taskModalIdx)"
                                    :disabled="tasks[taskModalIdx].loading"
                                    class="inline-flex items-center gap-1.5 px-3 py-1.5 bg-emerald-600 text-white text-xs font-medium rounded-lg hover:bg-emerald-700 disabled:opacity-50 transition-colors">
                                <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M5 13l4 4L19 7"/></svg>
                                Стоп
                            </button>
                        </span>

                        {{-- На проверке (review) --}}
                        <span x-show="tasks[taskModalIdx].status === 'review'"
                              class="inline-flex items-center gap-1 text-xs text-sky-600 font-medium">
                            <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
                            На проверке
                        </span>

                        {{-- Выполнено (completed) --}}
                        <span x-show="tasks[taskModalIdx].status === 'completed'"
                              class="inline-flex items-center gap-1 text-xs text-emerald-600 font-medium">
                            <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M5 13l4 4L19 7"/></svg>
                            Выполнено
                        </span>
                    </div>
                </div>

                {{-- Принудительное закрытие: доступно, пока задача у сотрудника (не на проверке/не закрыта) --}}
                <template x-if="tasks[taskModalIdx].type === 'planned' && !tasks[taskModalIdx].review_for_head
                                && ['pending','running','paused','rework'].includes(tasks[taskModalIdx].status)">
                    <div class="mt-1.5 text-right">
                        <button @click="openForceClose(taskModalIdx)"
                                class="text-xs text-slate-400 hover:text-amber-600 underline decoration-dotted underline-offset-2 transition-colors">
                            Закрыть принудительно…
                        </button>
                    </div>
                </template>

                {{-- Причина принудительного закрытия (видна и главбуху на проверке) --}}
                <template x-if="tasks[taskModalIdx].force_closed">
                    <div class="mt-3 bg-amber-50 border border-amber-200 rounded-xl px-4 py-2.5">
                        <p class="text-xs font-semibold text-amber-700 mb-0.5">Закрыта принудительно — причина</p>
                        <p class="text-sm text-amber-800 whitespace-pre-line" x-text="tasks[taskModalIdx].force_close_comment || '—'"></p>
                    </div>
                </template>

                <div class="mt-4 space-y-3">
                    <template x-if="tasks[taskModalIdx].description">
                        <div>
                            <p class="text-xs font-semibold text-slate-400 uppercase tracking-wider mb-0.5">Описание</p>
                            <p class="text-sm text-slate-600 whitespace-pre-line" x-text="tasks[taskModalIdx].description"></p>
                        </div>
                    </template>
                    {{-- Что автор задачи дописал к описанию из каталога — про этот конкретный раз --}}
                    <template x-if="tasks[taskModalIdx].clarification">
                        <div>
                            <p class="text-xs font-semibold text-amber-600 uppercase tracking-wider mb-0.5">Уточнение</p>
                            <p class="text-sm text-slate-700 whitespace-pre-line" x-text="tasks[taskModalIdx].clarification"></p>
                        </div>
                    </template>
                    <template x-if="tasks[taskModalIdx].comment">
                        <div>
                            <p class="text-xs font-semibold text-slate-400 uppercase tracking-wider mb-0.5">Комментарий</p>
                            <p class="text-sm text-slate-600 whitespace-pre-line" x-text="tasks[taskModalIdx].comment"></p>
                        </div>
                    </template>
                    <template x-if="tasks[taskModalIdx].review_comment">
                        <div>
                            <p class="text-xs font-semibold text-rose-500 uppercase tracking-wider mb-0.5">Комментарий проверяющего</p>
                            <p class="text-sm text-rose-700 whitespace-pre-line" x-text="tasks[taskModalIdx].review_comment"></p>
                        </div>
                    </template>
                    <template x-if="!tasks[taskModalIdx].description && !tasks[taskModalIdx].clarification && !tasks[taskModalIdx].comment && !tasks[taskModalIdx].review_comment">
                        <p class="text-sm text-slate-400 italic">Описание и комментарий не заполнены</p>
                    </template>
                </div>

                {{-- Моя заметка: личный комментарий сотрудника по задаче (автосохранение по blur) --}}
                <div class="mt-4 pt-4 border-t border-slate-100">
                    <label class="block text-xs font-semibold text-indigo-500 uppercase tracking-wider mb-1.5">Моя заметка</label>
                    <textarea rows="2"
                              :value="tasks[taskModalIdx].employee_comment"
                              @change="saveComment(taskModalIdx, $event.target.value)"
                              placeholder="Нюансы по задаче — чтобы вспомнить позже"
                              class="block w-full px-3 py-2 border border-slate-200 rounded-xl text-sm text-slate-700 placeholder-slate-400 focus:outline-none focus:ring-2 focus:ring-indigo-500/20 focus:border-indigo-500/50 whitespace-pre-line"></textarea>
                    <p class="text-xs text-slate-400 mt-1">Сохраняется автоматически</p>
                </div>

                <template x-if="tasks[taskModalIdx].allows_quantity">
                    <div class="mt-4 pt-4 border-t border-slate-100 flex items-center justify-between gap-3">
                        <div>
                            <p class="text-xs font-semibold text-slate-400 uppercase tracking-wider mb-0.5">Количество</p>
                            <p class="text-sm text-slate-600">План: <span class="font-medium text-slate-800" x-text="tasks[taskModalIdx].quantity"></span></p>
                        </div>
                        <div class="text-right">
                            <label class="text-xs text-slate-400 block mb-0.5">Факт</label>
                            <input type="number" min="0"
                                   :placeholder="tasks[taskModalIdx].quantity"
                                   :value="tasks[taskModalIdx].actual_quantity"
                                   @change="updateRootQuantity(taskModalIdx, $event.target.value)"
                                   class="w-20 px-2 py-1 border border-slate-200 rounded-lg text-sm text-right focus:outline-none focus:ring-2 focus:ring-indigo-500/20 focus:border-indigo-500">
                        </div>
                    </div>
                </template>

                <template x-if="tasks[taskModalIdx].requires_document || tasks[taskModalIdx].type === 'adhoc'">
                    <div class="mt-4 pt-4 border-t border-slate-100">
                        <div class="flex items-center justify-between gap-3 mb-1.5">
                            <p class="text-xs font-semibold text-slate-400 uppercase tracking-wider"
                               x-text="tasks[taskModalIdx].requires_document ? 'Документы для закрытия' : 'Документы (необязательно)'"></p>
                            {{-- Снять требование может только автор: исполнитель поручения обойти его не может. --}}
                            <button type="button"
                                    x-show="tasks[taskModalIdx].type === 'adhoc' && tasks[taskModalIdx].requires_document && tasks[taskModalIdx].can_waive_document && !['completed', 'review'].includes(tasks[taskModalIdx].status)"
                                    @click="waiveDocument(taskModalIdx)"
                                    class="text-xs text-slate-500 hover:text-indigo-600 underline">Документ не нужен</button>
                        </div>
                        <div class="space-y-1">
                            {{-- PDF и Excel открываются тут же в окне (это нужно проверяющему,
                                 чтобы не скачивать файл ради приёмки), рядом иконка скачивания.
                                 Остальные типы — как раньше, ссылкой. --}}
                            <template x-for="doc in (tasks[taskModalIdx].documents || [])" :key="doc.id">
                                <div class="flex items-center gap-2">
                                    <template x-if="canPreviewDoc(doc)">
                                        {{-- Ссылка, а не кнопка: Ctrl+клик и колёсико откроют вкладку сами --}}
                                        <a :href="docTabUrl(doc)" @click="openDocFromLink($event, doc)"
                                           title="Посмотреть, не покидая страницу"
                                           class="inline-flex items-center gap-1.5 text-sm text-indigo-600 hover:text-indigo-800 underline truncate max-w-[240px] min-w-0">
                                            <svg class="w-4 h-4 flex-shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"/><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z"/></svg>
                                            <span class="truncate" x-text="doc.name"></span>
                                        </a>
                                    </template>
                                    <template x-if="!canPreviewDoc(doc)">
                                        <a :href="doc.url" target="_blank"
                                           class="inline-flex items-center gap-1.5 text-sm text-indigo-600 hover:text-indigo-800 underline truncate max-w-[260px]">
                                            <svg class="w-4 h-4 flex-shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"/></svg>
                                            <span x-text="doc.name"></span>
                                        </a>
                                    </template>
                                    <span x-show="doc.from_author" class="flex-shrink-0 text-xs text-slate-400" title="Приложен автором при создании задачи, в зачёт закрытия не идёт">от автора</span>
                                    <a x-show="canPreviewDoc(doc)" :href="docTabUrl(doc)" target="_blank" title="Открыть во вкладке"
                                       class="flex-shrink-0 text-slate-300 hover:text-slate-500 transition-colors">
                                        <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 6H6a2 2 0 00-2 2v10a2 2 0 002 2h10a2 2 0 002-2v-4M14 4h6m0 0v6m0-6L10 14"/></svg>
                                    </a>
                                    <a x-show="canPreviewDoc(doc)" :href="doc.url" title="Скачать"
                                       class="flex-shrink-0 text-slate-300 hover:text-slate-500 transition-colors">
                                        <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-4l-4 4m0 0l-4-4m4 4V4"/></svg>
                                    </a>
                                    <button x-show="canEditDocs(tasks[taskModalIdx])"
                                            @click="deleteRootDocument(taskModalIdx, doc.id)"
                                            title="Удалить документ"
                                            class="text-slate-300 hover:text-rose-500 transition-colors flex-shrink-0">
                                        <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/></svg>
                                    </button>
                                </div>
                            </template>
                            <template x-if="(tasks[taskModalIdx].documents || []).length === 0 && !tasks[taskModalIdx].doc_uploading">
                                <span class="text-sm text-slate-400 italic">Не прикреплены</span>
                            </template>
                        </div>
                        <div x-show="canEditDocs(tasks[taskModalIdx])" class="flex items-center gap-2 mt-2">
                            <span x-show="tasks[taskModalIdx].doc_uploading" class="inline-flex items-center gap-2 text-sm text-slate-500"><x-kubik-loader :size="16" />Загрузка...</span>
                            <label class="ml-auto inline-flex items-center gap-1.5 px-3 py-1.5 bg-slate-100 text-slate-600 text-xs font-medium rounded-lg hover:bg-slate-200 cursor-pointer transition-colors"
                                   :class="tasks[taskModalIdx].doc_uploading ? 'opacity-50 pointer-events-none' : ''">
                                <span x-text="(tasks[taskModalIdx].documents || []).length ? 'Прикрепить ещё' : 'Выбрать файлы'"></span>
                                {{-- БП в автопроверке: сужаем выбор в проводнике, чтобы человек не узнавал
                                     об отказе уже после загрузки. Сервер проверяет то же самое. --}}
                                <input type="file" multiple class="hidden"
                                       :accept="tasks[taskModalIdx].autoaudit ? '.pdf,.xls,.xlsx' : null"
                                       @change="selectRootDocument(taskModalIdx, $event)">
                            </label>
                        </div>
                        <p x-show="tasks[taskModalIdx].autoaudit" class="mt-1 text-xs text-slate-400">
                            Этот бизнес-процесс участвует в автопроверке: отчёт в PDF или выгрузка в Excel.
                        </p>
                    </div>
                </template>

                <template x-if="tasks[taskModalIdx].children && tasks[taskModalIdx].children.length > 0">
                    <div class="mt-5 pt-4 border-t border-slate-100">
                        <p class="text-xs font-semibold text-slate-400 uppercase tracking-wider mb-2">Подпункты</p>
                        <div class="space-y-1.5">
                            <template x-for="(child, cidx) in tasks[taskModalIdx].children" :key="child.id">
                                <div class="py-1">
                                    <label class="flex items-center gap-2.5 cursor-pointer"
                                           :class="child.status === 'review' ? 'opacity-60 cursor-not-allowed' : ''">
                                        <input type="checkbox"
                                               :checked="child.status === 'completed'"
                                               :disabled="child.loading || child.status === 'review'"
                                               @change="toggleChild(taskModalIdx, cidx)"
                                               class="w-4 h-4 text-indigo-600 border-slate-300 rounded focus:ring-indigo-500">
                                        <span class="text-sm flex-1"
                                              :class="child.status === 'completed' ? 'line-through text-slate-400' : 'text-slate-700'"
                                              x-text="child.name"></span>
                                        <span x-show="child.status === 'review'" class="text-xs text-sky-600 font-medium">на проверке</span>
                                        <span x-show="child.status === 'rework'" class="text-xs text-rose-600 font-medium">на доработку</span>
                                    </label>
                                    <template x-if="child.requires_document">
                                        <div class="mt-1 ml-6 text-xs">
                                            <template x-for="doc in (child.documents || [])" :key="doc.id">
                                                <div class="flex items-center gap-1.5 py-0.5">
                                                    <template x-if="canPreviewDoc(doc)">
                                                        <a :href="docTabUrl(doc)" @click="openDocFromLink($event, doc)"
                                                           title="Посмотреть, не покидая страницу"
                                                           class="inline-flex items-center gap-1 text-indigo-600 hover:text-indigo-800 underline truncate max-w-[170px] min-w-0">
                                                            <svg class="w-3.5 h-3.5 flex-shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"/><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z"/></svg>
                                                            <span class="truncate" x-text="doc.name"></span>
                                                        </a>
                                                    </template>
                                                    <template x-if="!canPreviewDoc(doc)">
                                                        <a :href="doc.url" target="_blank"
                                                           class="text-indigo-600 hover:text-indigo-800 underline truncate max-w-[180px]" x-text="doc.name"></a>
                                                    </template>
                                                    <a x-show="canPreviewDoc(doc)" :href="docTabUrl(doc)" target="_blank" title="Открыть во вкладке"
                                                       class="flex-shrink-0 text-slate-300 hover:text-slate-500 transition-colors">
                                                        <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 6H6a2 2 0 00-2 2v10a2 2 0 002 2h10a2 2 0 002-2v-4M14 4h6m0 0v6m0-6L10 14"/></svg>
                                                    </a>
                                                    <a x-show="canPreviewDoc(doc)" :href="doc.url" title="Скачать"
                                                       class="flex-shrink-0 text-slate-300 hover:text-slate-500 transition-colors">
                                                        <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-4l-4 4m0 0l-4-4m4 4V4"/></svg>
                                                    </a>
                                                    <button x-show="canEditDocs(tasks[taskModalIdx]) && child.status !== 'review'"
                                                            @click="deleteChildDocument(taskModalIdx, cidx, doc.id)"
                                                            title="Удалить документ"
                                                            class="text-slate-300 hover:text-rose-500 transition-colors flex-shrink-0">
                                                        <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/></svg>
                                                    </button>
                                                </div>
                                            </template>
                                            <div class="flex items-center gap-2 mt-0.5">
                                                <template x-if="(child.documents || []).length === 0 && !child.doc_uploading">
                                                    <span class="text-slate-400 italic">Документ не прикреплён</span>
                                                </template>
                                                <span x-show="child.doc_uploading" class="inline-flex items-center gap-1.5 text-slate-500"><x-kubik-loader :size="14" />Загрузка...</span>
                                                <label class="ml-auto inline-flex items-center px-2 py-1 bg-slate-100 text-slate-600 rounded-lg hover:bg-slate-200 cursor-pointer transition-colors"
                                                       :class="child.doc_uploading ? 'opacity-50 pointer-events-none' : ''">
                                                    <span x-text="(child.documents || []).length ? 'Прикрепить ещё' : 'Выбрать файлы'"></span>
                                                    <input type="file" multiple class="hidden" @change="selectChildDocument(taskModalIdx, cidx, $event)">
                                                </label>
                                            </div>
                                        </div>
                                    </template>
                                </div>
                            </template>
                        </div>
                    </div>
                </template>

                {{-- Удаление произвольной задачи: только для внеплановых (созданных вручную),
                     и не для строки проверки главбуха (там это чужая задача). --}}
                <template x-if="tasks[taskModalIdx].is_custom && !tasks[taskModalIdx].review_for_head">
                    <div class="mt-5 pt-4 border-t border-slate-100 flex justify-end">
                        <button @click.prevent="deleteConfirm = { show: true, idx: taskModalIdx }"
                                class="inline-flex items-center gap-1.5 px-3 py-1.5 text-rose-600 text-xs font-medium rounded-lg hover:bg-rose-50 transition-colors">
                            <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16"/></svg>
                            Удалить задачу
                        </button>
                    </div>
                </template>
            </div>
        </template>
    </div>

    {{-- ===== ПОДТВЕРЖДЕНИЕ УДАЛЕНИЯ ПРОИЗВОЛЬНОЙ ЗАДАЧИ ===== --}}
    <div x-show="deleteConfirm.show"
         x-transition:enter="ease-out duration-200"
         x-transition:enter-start="opacity-0"
         x-transition:enter-end="opacity-100"
         x-transition:leave="ease-in duration-150"
         x-transition:leave-start="opacity-100"
         x-transition:leave-end="opacity-0"
         class="fixed inset-0 z-[60] flex items-center justify-center bg-black/40 px-4"
         @click.self="deleteConfirm = { show: false, idx: null }"
         @keydown.escape.window="deleteConfirm = { show: false, idx: null }"
         style="display:none">
        <div class="bg-white rounded-2xl shadow-2xl w-full max-w-sm mx-4 p-6">
            <h3 class="text-base font-semibold text-slate-800">Удалить задачу?</h3>
            <p class="text-sm text-slate-500 mt-1.5">
                Задача
                <span class="font-medium text-slate-700" x-text="deleteConfirm.idx !== null ? tasks[deleteConfirm.idx].name : ''"></span>
                будет удалена без возможности восстановления.
            </p>
            <div class="mt-5 flex justify-end gap-2">
                <button @click="deleteConfirm = { show: false, idx: null }"
                        class="px-4 py-2 text-sm text-slate-600 font-medium rounded-lg hover:bg-slate-100 transition-colors">
                    Отмена
                </button>
                <button @click="deleteTask()"
                        class="inline-flex items-center gap-1.5 px-4 py-2 bg-rose-600 text-white text-sm font-medium rounded-lg hover:bg-rose-700 transition-colors">
                    Удалить
                </button>
            </div>
        </div>
    </div>

    {{-- ===== МОДАЛ ВЫПОЛНЕННОЙ ЗАДАЧИ (история, только чтение) ===== --}}
    <div x-show="completedItem !== null"
         x-transition:enter="ease-out duration-200"
         x-transition:enter-start="opacity-0"
         x-transition:enter-end="opacity-100"
         x-transition:leave="ease-in duration-150"
         x-transition:leave-start="opacity-100"
         x-transition:leave-end="opacity-0"
         class="fixed inset-0 z-50 flex items-center justify-center bg-black/40 px-4"
         @click.self="completedItem = null"
         {{-- Escape закрывает сначала просмотрщик документа, и только потом карточку задачи --}}
         @keydown.escape.window="docViewer.show ? closeDocViewer() : (completedItem = null)"
         style="display:none">
        <template x-if="completedItem !== null">
            <div class="bg-white rounded-2xl shadow-2xl w-full max-w-lg mx-4 p-6 max-h-[85vh] overflow-y-auto">
                <div class="flex items-start justify-between gap-4">
                    <div class="min-w-0">
                        <h3 class="text-base font-semibold text-slate-800">
                            <span x-text="completedItem.name"></span>
                            <span x-show="completedItem.branch_label"
                                  class="ml-1 inline-flex items-center gap-0.5 px-1.5 py-0.5 rounded text-xs font-medium bg-purple-100 text-purple-700 align-middle">
                                <svg class="w-3 h-3" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 21V5a2 2 0 00-2-2H7a2 2 0 00-2 2v16m14 0h2m-2 0h-5m-9 0H3m2 0h5M9 7h1m-1 4h1m4-4h1m-1 4h1m-5 6h4"/></svg>
                                <span x-text="completedItem.branch_label"></span>
                            </span>
                        </h3>
                        <p class="text-sm text-slate-500 mt-0.5">
                            <span x-text="completedItem.client_name"></span><span x-show="periodLabel(completedItem)" class="text-slate-700 font-medium" x-text="' · ' + periodLabel(completedItem)"></span>
                        </p>
                    </div>
                    <button @click="completedItem = null" class="text-slate-300 hover:text-slate-500 transition-colors flex-shrink-0">
                        <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/></svg>
                    </button>
                </div>

                {{-- Плашка «выполнено» (+ кто выполнил, если это задача бухгалтера) --}}
                <div x-show="!completedItem.handed_to_name" class="mt-4 flex items-center gap-2 bg-emerald-50 border border-emerald-100 rounded-xl px-4 py-2.5 text-sm text-emerald-700">
                    <svg class="w-4 h-4 flex-shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M5 13l4 4L19 7"/></svg>
                    <span>Выполнено · <span x-text="fmtCompleted(completedItem.completed_at)"></span><span x-show="completedItem.doer_name" x-text="' · бухгалтер: ' + completedItem.doer_name"></span></span>
                </div>
                <div x-show="completedItem.handed_to_name" class="mt-4 flex items-center gap-2 bg-slate-50 border border-slate-200 rounded-xl px-4 py-2.5 text-sm text-slate-600">
                    <svg class="w-4 h-4 flex-shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 7l5 5m0 0l-5 5m5-5H6"/></svg>
                    <span>Передана · <span x-text="completedItem.handed_to_name"></span> · <span x-text="fmtCompleted(completedItem.completed_at)"></span></span>
                </div>

                {{-- Закрыта принудительно: без документа/подпунктов, с обязательной причиной --}}
                <template x-if="completedItem.force_closed">
                    <div class="mt-3 bg-amber-50 border border-amber-200 rounded-xl px-4 py-2.5">
                        <p class="text-xs font-semibold text-amber-700 mb-0.5">Закрыта принудительно — причина</p>
                        <p class="text-sm text-amber-800 whitespace-pre-line" x-text="completedItem.force_close_comment || '—'"></p>
                    </div>
                </template>

                {{-- Затрачено + периодичность --}}
                <div class="mt-4 flex items-center gap-6 bg-slate-50 rounded-xl px-4 py-3">
                    <div>
                        <p class="text-xs font-semibold text-slate-400 uppercase tracking-wider mb-0.5">Затрачено</p>
                        <p class="font-mono text-base font-semibold text-slate-700" x-text="formatTime(completedItem.elapsed_seconds)"></p>
                    </div>
                    <template x-if="completedItem.periodicity">
                        <div>
                            <p class="text-xs font-semibold text-slate-400 uppercase tracking-wider mb-0.5">Периодичность</p>
                            <span class="inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium bg-slate-100 text-slate-600" x-text="completedItem.periodicity"></span>
                        </div>
                    </template>
                </div>

                <div class="mt-4 space-y-3">
                    <template x-if="completedItem.description">
                        <div>
                            <p class="text-xs font-semibold text-slate-400 uppercase tracking-wider mb-0.5">Описание</p>
                            <p class="text-sm text-slate-600 whitespace-pre-line" x-text="completedItem.description"></p>
                        </div>
                    </template>
                    <template x-if="completedItem.clarification">
                        <div>
                            <p class="text-xs font-semibold text-amber-600 uppercase tracking-wider mb-0.5">Уточнение</p>
                            <p class="text-sm text-slate-700 whitespace-pre-line" x-text="completedItem.clarification"></p>
                        </div>
                    </template>
                    <template x-if="completedItem.comment">
                        <div>
                            <p class="text-xs font-semibold text-slate-400 uppercase tracking-wider mb-0.5">Комментарий</p>
                            <p class="text-sm text-slate-600 whitespace-pre-line" x-text="completedItem.comment"></p>
                        </div>
                    </template>
                    <template x-if="!completedItem.description && !completedItem.comment">
                        <p class="text-sm text-slate-400 italic">Описание и комментарий не заполнены</p>
                    </template>
                </div>

                {{-- Моя заметка: остаётся редактируемой и в выполненных (autosave по blur).
                     Чужая задача (comment_url = null) — заметка бухгалтера только для чтения. --}}
                <template x-if="completedItem.comment_url">
                    <div class="mt-4 pt-4 border-t border-slate-100">
                        <label class="block text-xs font-semibold text-indigo-500 uppercase tracking-wider mb-1.5">Моя заметка</label>
                        <textarea rows="2"
                                  :value="completedItem.employee_comment"
                                  @change="saveCompletedComment(completedItem, $event.target.value)"
                                  placeholder="Нюансы по задаче — чтобы вспомнить позже"
                                  class="block w-full px-3 py-2 border border-slate-200 rounded-xl text-sm text-slate-700 placeholder-slate-400 focus:outline-none focus:ring-2 focus:ring-indigo-500/20 focus:border-indigo-500/50 whitespace-pre-line"></textarea>
                        <p class="text-xs text-slate-400 mt-1">Сохраняется автоматически</p>
                    </div>
                </template>
                <template x-if="!completedItem.comment_url && completedItem.employee_comment">
                    <div class="mt-4 pt-4 border-t border-slate-100">
                        <label class="block text-xs font-semibold text-indigo-500 uppercase tracking-wider mb-1.5">Заметка бухгалтера</label>
                        <p class="text-sm text-slate-600 whitespace-pre-line" x-text="completedItem.employee_comment"></p>
                    </div>
                </template>

                {{-- Количество (план / факт) --}}
                <template x-if="completedItem.allows_quantity">
                    <div class="mt-4 pt-4 border-t border-slate-100 flex items-center gap-8">
                        <div>
                            <p class="text-xs font-semibold text-slate-400 uppercase tracking-wider mb-0.5">План</p>
                            <p class="text-sm font-medium text-slate-800" x-text="completedItem.quantity"></p>
                        </div>
                        <div>
                            <p class="text-xs font-semibold text-slate-400 uppercase tracking-wider mb-0.5">Факт</p>
                            <p class="text-sm font-medium text-slate-800" x-text="completedItem.actual_quantity ?? '—'"></p>
                        </div>
                    </div>
                </template>

                {{-- Документы --}}
                <template x-if="completedItem.requires_document || (completedItem.documents || []).length > 0">
                    <div class="mt-4 pt-4 border-t border-slate-100">
                        <p class="text-xs font-semibold text-slate-400 uppercase tracking-wider mb-1.5">Прикреплённые документы</p>
                        <div class="space-y-1">
                            {{-- PDF и Excel открываются тут же в окне,
                                 рядом иконка скачивания. Остальные типы — как раньше, ссылкой. --}}
                            <template x-for="doc in (completedItem.documents || [])" :key="doc.id">
                                <div class="flex items-center gap-1.5 max-w-[340px]">
                                    <template x-if="canPreviewDoc(doc)">
                                        <a :href="docTabUrl(doc)" @click="openDocFromLink($event, doc)"
                                           title="Посмотреть, не покидая страницу"
                                           class="flex items-center gap-1.5 text-sm text-indigo-600 hover:text-indigo-800 underline truncate min-w-0">
                                            <svg class="w-4 h-4 flex-shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"/><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z"/></svg>
                                            <span class="truncate" x-text="doc.name"></span>
                                        </a>
                                    </template>
                                    <template x-if="!canPreviewDoc(doc)">
                                        <a :href="doc.url" target="_blank"
                                           class="flex items-center gap-1.5 text-sm text-indigo-600 hover:text-indigo-800 underline truncate min-w-0">
                                            <svg class="w-4 h-4 flex-shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"/></svg>
                                            <span class="truncate" x-text="doc.name"></span>
                                        </a>
                                    </template>
                                    <a x-show="canPreviewDoc(doc)" :href="docTabUrl(doc)" target="_blank" title="Открыть во вкладке"
                                       class="flex-shrink-0 text-slate-300 hover:text-slate-500 transition-colors">
                                        <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 6H6a2 2 0 00-2 2v10a2 2 0 002 2h10a2 2 0 002-2v-4M14 4h6m0 0v6m0-6L10 14"/></svg>
                                    </a>
                                    <a x-show="canPreviewDoc(doc)" :href="doc.url" title="Скачать"
                                       class="flex-shrink-0 text-slate-300 hover:text-slate-500 transition-colors">
                                        <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-4l-4 4m0 0l-4-4m4 4V4"/></svg>
                                    </a>
                                </div>
                            </template>
                            <template x-if="(completedItem.documents || []).length === 0">
                                <span class="text-sm text-slate-400 italic">Документы не прикреплены</span>
                            </template>
                        </div>
                    </div>
                </template>

                {{-- Подпункты (read-only) --}}
                <template x-if="completedItem.children && completedItem.children.length > 0">
                    <div class="mt-5 pt-4 border-t border-slate-100">
                        <p class="text-xs font-semibold text-slate-400 uppercase tracking-wider mb-2">Подпункты</p>
                        <div class="space-y-1.5">
                            <template x-for="child in completedItem.children" :key="child.id">
                                <div class="py-1">
                                    <div class="flex items-center gap-2.5">
                                        <span class="flex-shrink-0 w-4 h-4 inline-flex items-center justify-center rounded-full"
                                              :class="child.status === 'completed' ? 'bg-emerald-100 text-emerald-600' : 'border border-slate-300'">
                                            <svg x-show="child.status === 'completed'" class="w-3 h-3" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="3" d="M5 13l4 4L19 7"/></svg>
                                        </span>
                                        <span class="text-sm flex-1"
                                              :class="child.status === 'completed' ? 'line-through text-slate-400' : 'text-slate-700'"
                                              x-text="child.name"></span>
                                    </div>
                                    <template x-if="child.requires_document && (child.documents || []).length > 0">
                                        <div class="mt-1 text-xs space-y-0.5" style="margin-left:1.625rem">
                                            <template x-for="doc in (child.documents || [])" :key="doc.id">
                                                <div class="flex items-center gap-1 max-w-[280px]">
                                                    <template x-if="canPreviewDoc(doc)">
                                                        <a :href="docTabUrl(doc)" @click="openDocFromLink($event, doc)"
                                                           title="Посмотреть, не покидая страницу"
                                                           class="flex items-center gap-1 text-indigo-600 hover:text-indigo-800 underline truncate min-w-0">
                                                            <svg class="w-3.5 h-3.5 flex-shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"/><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z"/></svg>
                                                            <span class="truncate" x-text="doc.name"></span>
                                                        </a>
                                                    </template>
                                                    <template x-if="!canPreviewDoc(doc)">
                                                        <a :href="doc.url" target="_blank"
                                                           class="flex items-center gap-1 text-indigo-600 hover:text-indigo-800 underline truncate min-w-0">
                                                            <svg class="w-3.5 h-3.5 flex-shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"/></svg>
                                                            <span class="truncate" x-text="doc.name"></span>
                                                        </a>
                                                    </template>
                                                    <a x-show="canPreviewDoc(doc)" :href="docTabUrl(doc)" target="_blank" title="Открыть во вкладке"
                                                       class="flex-shrink-0 text-slate-300 hover:text-slate-500 transition-colors">
                                                        <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 6H6a2 2 0 00-2 2v10a2 2 0 002 2h10a2 2 0 002-2v-4M14 4h6m0 0v6m0-6L10 14"/></svg>
                                                    </a>
                                                </div>
                                            </template>
                                        </div>
                                    </template>
                                </div>
                            </template>
                        </div>
                    </div>
                </template>
            </div>
        </template>
    </div>

    {{-- Просмотрщик документа: поверх карточки задачи, чтобы, закрыв его, вернуться к деталям.
         PDF рисует сам браузер — iframe на ссылку с ?inline=1. Excel он не умеет вовсе,
         поэтому таблицу разбирает сервер, а тут она превращается в обычную таблицу. --}}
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

    @include('partials.column-filter-menu')

</div>

@include('partials.column-filter-engine')

<script>
// Колонки вкладки «Список», у которых есть воронка. «Время» не фильтруется: там
// секундомер, у каждой строки своё значение. Срок («Просрочено», «Сегодня») остаётся
// кнопками над таблицей: это не значение колонки, а состояние на сегодня.
const TASK_FACETS = [
    { key: 'name',             title: 'Задача',          type: 'text' },
    { key: 'client',           title: 'Компания',        type: 'client' },
    // Исполнитель: колонка и воронка видны только при включённом тумблере «Задачи
    // бухгалтеров». Пока в списке одни свои задачи, отбирать по исполнителю нечего.
    { key: 'doer',             title: 'Исполнитель',     type: 'doer' },
    { key: 'periodicity',      title: 'Периодичность',   type: 'text' },
    { key: 'reporting_period', title: 'Отчётный период', type: 'text' },
    // Стадии перечисляем в рабочем порядке, а не по алфавиту: список читается
    // как путь задачи от «не начата» до «на проверке».
    { key: 'status',           title: 'Действия',        type: 'status',
      order: ['pending', 'running', 'paused', 'rework', 'review'] },
];

/** Подписи стадий работы для воронки «Действия». */
const TASK_STATUS_LABELS = {
    pending: 'Не начата',
    running: 'В работе',
    paused:  'На паузе',
    rework:  'На доработку',
    review:  'На проверке',
};

function buhTasks(initialTasks, year, month, allClients, employees, currentEmployeeId, catalog, hasTeam, assignedTasks, assignedAlertCount, assignedDoneDays, employeeClients, maxBatchTasks) {
    // File-объекты держим вне реактивного state — Alpine оборачивает объекты в Proxy,
    // что ломает внутренние методы File/Blob при передаче в FormData
    const pendingFiles = new Map();
    // Сколько строк рисуем в полях с поиском (компания, услуга) до уточнения запроса.
    const PICKER_LIMIT = 50;
    // Режим «По компаниям»: строк с галочкой и выбором исполнителя рисуем не больше этого.
    const COMPANY_ROWS_LIMIT = 300;

    // Кому можно поручить каждую компанию: {id компании: [id сотрудников]}, ответственный
    // первым. Только работающие (список employees): уволенному поручать нельзя.
    const assignable = new Set((employees || []).map(e => e.id));
    const clientPerformers = {};
    for (const [employeeId, clientIds] of Object.entries(employeeClients || {})) {
        if (!assignable.has(Number(employeeId))) continue;
        clientIds.forEach(c => (clientPerformers[c] = clientPerformers[c] || []).push(Number(employeeId)));
    }
    (allClients || []).forEach(c => {
        const list = clientPerformers[c.id];
        if (list && c.responsible_employee_id) {
            list.sort((a, b) => (b === c.responsible_employee_id) - (a === c.responsible_employee_id));
        }
    });
    // Кэш окна видимости вне реактивного state (чтобы геттер не пересобирал Set на каждую строку)
    let visibleCache = { key: null, list: [] };
    // Кэш полного отфильтрованного списка (до среза прокрутки). Отдельно от visibleCache:
    // при прокрутке меняется только срез, а отбор на паре тысяч строк пересчитывать незачем.
    let filteredCache = { key: null, list: [] };
    // Кэш матрицы чеклиста: тяжёлый расчёт (проход по всем задачам) не должен повторяться
    // на каждое из тысяч обращений из ячеек. Инвалидируется по сигнатуре ниже.
    let checklistCache = { key: null, data: null };
    // Кэш фильтрации «Выполненных» — тоже вне реактивного state: запись в реактивное
    // свойство прямо из геттера гоняла бы Alpine по кругу.
    let completedCache = { key: null, list: [] };

    return withColumnFilters(TASK_FACETS, {
        tasks: initialTasks.map((t, i) => ({
            ...t,
            loading: false,
            client_resumed_at: null,
            _seq: i,
            doc_uploading: false,
            children: (t.children || []).map(c => ({ ...c, doc_uploading: false })),
        })),
        // Вкладка «Выполненные» грузится при первом открытии (completedTab): со страницей
        // она стоила трети её времени, а заходят туда не каждый раз.
        completed: [],
        completedLoaded: false,
        completedLoading: false,
        // Вопросы автоаудита к этому бухгалтеру (см. AutoAuditQuestions). Отдельно от tasks:
        // это не задачи, и счётчики, таймеры и чеклист их не касаются.
        auditQuestions: JSON.parse(document.getElementById('audit-questions-data')?.textContent || '[]'),
        auditOnly: false,
        auditModal: { show: false, q: null, mode: 'explain', body: '', target: null, saving: false, error: '' },
        completedPage: 1,
        completedPerPage: 20,
        completedItem: null,
        // Фильтры вкладки «Выполненные». Вся история (90 дней) уже на клиенте,
        // поэтому фильтруем без запросов к серверу — результат мгновенный.
        completedSearch: '',        // поиск по названию, компании, заметке, исполнителю
        completedClient: 'all',     // 'all' | client_id
        completedPeriod: 'all',     // 'all' | 'today' | 'd7' | 'd30' — по дате выполнения
        completedDoer: 'all',       // 'all' | 'mine' (свои) | employee_id
        completedWithDoc: false,    // «Только с документом» — по умолчанию выключен, ничего не прячем
        // Просмотр документа прямо в окне: PDF отдаётся браузеру с ?inline=1,
        // дальше его рисует встроенный просмотрщик браузера в iframe.
        docViewer: { show: false, name: '', url: '', tabUrl: '', sheet: false },
        sheetView: sheetPreview(),
        year,
        month,
        allClients,
        employees: employees || [],
        // Форма «Добавить задачу»: какие компании закреплены за каждым сотрудником
        // ({id сотрудника: [id компаний]}) и сколько задач можно создать за раз.
        employeeClients: employeeClients || {},
        maxBatchTasks,
        currentEmployeeId,
        viewMode: 'list',
        checklistFilter: { group: '', period: '' }, // совместный фильтр столбцов чеклиста (группа + период)
        ticker: null,
        now: Math.floor(Date.now() / 1000),
        // Текущие задачи бухгалтеров по моим клиентам. Своей вкладки у них больше нет:
        // они подмешиваются в основной список тумблером ниже. Грузятся при первом
        // включении (teamTab): у главбуха на всю фирму это заметная часть времени страницы.
        // hasTeam от сервера решает только, показывать ли тумблер; teamMembers нужен
        // подписям в воронке «Исполнитель».
        hasTeam: !!hasTeam,
        teamLoaded: false,
        teamLoading: false,
        teamMembers: [],

        // Тумблер «Задачи бухгалтеров» в основном списке. Выключен: человек видит свой
        // список, как и раньше. Включён: в тот же список подмешиваются задачи его
        // бухгалтеров, и становится видно, что осталось по компании целиком, а не только
        // за собой. Компанию при этом выбирать не обязательно: это два независимых фильтра.
        showTeam: false,

        // Те же задачи бухгалтеров, но в форме строки основного списка (см. loadTeam).
        // Держим отдельным массивом, а не подмешиваем в tasks: по tasks считаются свои
        // счётчики (прогресс, «поручено мне», чеклист), и чужие строки исказили бы их все разом.
        teamRows: [],
        // Вкладка «Я поручил»: задачи, заведённые другим сотрудникам
        // loading проставляем явно: строка приходит с сервера без него, а по нему
        // считается disabled у кнопок «Принять»/«Вернуть».
        assignedTasks: (assignedTasks || []).map(t => ({ ...t, loading: false })),
        assignedAlertCount: assignedAlertCount || 0,
        assignedDoneDays: assignedDoneDays || 30,
        assignedReject: { show: false, task: null, comment: '' },
        todayStr: new Date().toLocaleDateString('en-CA'), // YYYY-MM-DD в локальной зоне (подсветка просрочки)
        // Поиск по активному списку: название, компания, филиал, отчётный период.
        // Две переменные, а не одна: в listSearchInput печатают, по listSearch отбирают.
        // На большом списке (пара тысяч задач) полный пересчёт стоит около четверти
        // секунды, и на каждой букве экран заметно замирал. Теперь пересчёт один — после
        // того, как человек допечатал.
        listSearchInput: '',
        listSearch: '',
        _searchTimer: null,
        dueFilter: 'all', // срок: 'all' | 'overdue' | 'today' (только вкладка «Список»)
        assignedOnly: false, // «Поручено мне»: только задачи, заведённые другим сотрудником
        sortBy: null, // null | 'due' (срок/периодичность) | 'period' (отчётный период)
        sortDir: null, // null = исходный порядок | 'asc' | 'desc'
        visibleLimit: 20, // бесконечная прокрутка списка: сколько строк отрисовано (по 20)
        _taskVer: 0, // версия статусов задач: растёт при изменениях, инвалидирует кэш чеклиста
        taskModalIdx: null,
        docRequiredModal: { show: false, taskIdx: null },
        checklistRequiredModal: { show: false, taskIdx: null },
        forceCloseModal: { show: false, taskIdx: null, reason: '', comment: '', error: '', saving: false }, // принудительное закрытие (обязательная причина)

        showCreateModal: false,
        startConfirm: { show: false, idx: null },
        openChildrenRows: {}, // uid задач, у которых подпункты раскрыты прямо в списке
        clockNotice: '',      // текст подсказки «задача поставлена на паузу»
        _clockNoticeTimer: null,
        deleteConfirm: { show: false, idx: null }, // модалка удаления произвольной задачи
        reviewReject: { show: false, idx: null, comment: '' }, // модалка «вернуть на доработку» (проверка главбухом)
        catalog: catalog || [],
        newTask: {
            source: 'custom',       // 'custom' | 'catalog'
            service_id: '',         // выбранная услуга из каталога (берём только имя)
            name: '', description: '', clarification: '', requires_review: false, requires_document: false, due_date: '',
            // Кому (несколько сотрудников) и отмеченные у каждого компании: {id: [id компаний]}.
            // Каждая пара «сотрудник + компания» станет отдельной задачей.
            employee_ids: [currentEmployeeId], chosenClients: {},
            // Режим «По компаниям»: {id компании: id исполнителя}.
            mode: 'employees', companyPicks: {},
        },
        companySearch: '',        // поиск в режиме «По компаниям»
        companyOnlyChosen: false, // показать только отмеченные компании
        bulkPerformer: '',        // «Поручить всем»: '' — ответственному
        assigneeOpen: {},   // свёрнут ли список компаний сотрудника (нет ключа — раскрыт)
        assigneeSearch: {}, // поиск по компаниям внутри списка сотрудника
        // Поиск в попапе «Добавить задачу»: компаний и услуг в списках сотни, прокруткой
        // нужную не найти. Оба списка уже на странице — фильтруем на месте, без запросов.
        // hi — подсвеченная строка, по ней работают ↑/↓ и Enter.
        picker: {
            employee: { open: false, q: '', hi: 0 },
            catalog:  { open: false, q: '', hi: 0 },
        },

        newTaskFileName: null,      // имя выбранного документа (сам File — в pendingFiles)
        // Дату трогали руками: после этого срок из каталога её больше не перебивает
        dueDateTouched: false,
        creating: false,
        createError: '',

        // --- Воронки в колонках ---
        // Общая механика (меню, счётчики, чипы, адрес страницы) живёт в движке
        // partials/column-filter-engine, общем с каталогом БП. Здесь — только свои
        // виды колонок и то, что считается отбором ДО них.

        /**
         * Все строки основного списка: свои плюс, при включённом тумблере, чужие.
         *
         * Одно место, откуда берут данные и список, и счётчики, и воронки. Иначе
         * тумблер пришлось бы вспоминать в каждом из них по отдельности.
         */
        get listSource() {
            return this.showTeam ? this.tasks.concat(this.teamRows) : this.tasks;
        },

        /** Кто делает задачу: у своих это я, у чужих исполнитель из строки. */
        doerId(task) {
            return task.doer_id ?? this.currentEmployeeId;
        },

        /** Подпись стадии работы: «Не начата», «В работе» и так далее. */
        stageLabel(status) {
            return TASK_STATUS_LABELS[status] || status;
        },

        /**
         * Подпись исполнителя в колонке и в воронке.
         *
         * Свои задачи подписываем «Мои», а не именем: имя владельца экрана в каждой строке
         * это шум, читают-то как раз чужие строки. Первое лицо («Я») в деловом интерфейсе
         * звучит по-домашнему, поэтому притяжательное.
         */
        doerLabel(task) {
            if (String(this.doerId(task)) === String(this.currentEmployeeId)) return 'Мои';

            return task.doer_name || 'Бухгалтер';
        },

        /**
         * По чему движок считает значения и счётчики воронок.
         *
         * Выполненные исключаем: в активном списке их нет, и в счётчике они обещали бы
         * строки, которых на экране не появится.
         */
        get facetSource() {
            return this.listSource.filter(t => t.status !== 'completed');
        },

        /** Значения задачи по колонке: ключ для сравнения плюс подпись для человека. */
        facetEntries(task, key) {
            if (key === 'client') {
                return [{
                    value: task.client_id == null ? '' : String(task.client_id),
                    label: task.client_name || 'Без компании',
                }];
            }

            if (key === 'status') {
                const status = task.status || 'pending';

                return [{ value: status, label: TASK_STATUS_LABELS[status] || status }];
            }

            if (key === 'doer') {
                return [{ value: String(this.doerId(task)), label: this.doerLabel(task) }];
            }

            const raw = (task[key] ?? '').toString().trim();

            return [{ value: raw.toLowerCase(), label: raw === '' ? 'Не задано' : raw }];
        },

        /**
         * Подпись значения для меню и чипов.
         *
         * Компанию и стадию берём из справочников, а не из задач: значение могло
         * приехать ссылкой, когда таких задач у сотрудника уже нет, и в чипе оказался
         * бы номер компании вместо названия.
         */
        facetLabel(key, value) {
            if (key === 'client') {
                if (value === '') return 'Без компании';
                const client = (this.allClients || []).find(c => String(c.id) === value);

                return client ? client.name : value;
            }

            if (key === 'status') return TASK_STATUS_LABELS[value] || value;

            if (key === 'doer') {
                if (String(value) === String(this.currentEmployeeId)) return 'Мои';
                const member = (this.teamMembers || []).find(m => String(m.id) === String(value));
                if (member) return member.name;
                // teamMembers собран по задачам «в работе у бухгалтера». Задача, дошедшая до
                // проверки, лежит уже в моём списке, и её исполнителя там может не быть.
                const task = this.listSource.find(t => String(this.doerId(t)) === String(value));

                return task ? this.doerLabel(task) : value;
            }

            if (value === '') return 'Не задано';

            const task = this.tasks.find(t => (t[key] ?? '').toString().trim().toLowerCase() === value);

            return task ? (task[key] ?? '').toString().trim() : value;
        },

        /**
         * Отбор ДО воронок: поиск, срочность и «поручено мне».
         *
         * По нему движок считает счётчики значений, поэтому цифры в меню согласованы
         * с тем, что человек уже отобрал кнопками над таблицей.
         */
        matchesBase(task) {
            return this.matchesDue(task) && this.matchesSearch(task) && this.matchesAssigned(task);
        },

        /** Хвост любого изменения отбора: меню, показ с начала, память и адрес страницы. */
        afterFilterChange() {
            this.refreshMenuOptions();
            this.visibleLimit = 20;
            this._saveListFilters();
            this._syncListFiltersToUrl();
        },

        // Фильтр по сроку (только «Список»): 'all' | 'overdue' | 'today'.
        // Считаем ровно через urgency() — то же правило, по которому строка красится и
        // получает бейдж, и по которому она попадает в группу. Иначе кнопка «Просрочено»
        // подмешивала бы задачи на проверке (дата в прошлом, но у бухгалтера их уже нет),
        // и они падали бы в группу «Остальные» — выглядело как «показывает не только просроченные».
        matchesDue(task) {
            if (this.dueFilter === 'all') return true;
            return this.urgency(task) === this.dueFilter;
        },

        // Поиск по списку. Ищем в том, что человек видит в строке: название, компания,
        // филиал и отчётный период — этого хватает, чтобы найти задачу за пару букв.
        //
        // Слова ищутся по отдельности и по всем полям сразу: «ромашка ндс» находит задачу
        // по НДС у Ромашки, хотя эти слова лежат в разных колонках. Порядок не важен,
        // лишние пробелы не мешают. Плата — точную фразу с пробелом искать нельзя
        // («отчёт по» = «отчёт» И «по»), но для этого списка так удобнее.
        // Фильтр «Поручено мне»: задачи, которые завёл не сам исполнитель. Их легко
        // не заметить среди плановых, поэтому им отдельная кнопка, а не пункт в списке
        // состояний — там про стадию работы, а это про происхождение задачи.
        matchesAssigned(task) {
            return !this.assignedOnly || !!task.assigned_by_name;
        },

        matchesSearch(task) {
            const words = this.listSearch.toLowerCase().split(/\s+/).filter(Boolean);
            if (words.length === 0) return true;

            const haystack = [task.name, task.client_name, task.branch_label, task.reporting_period]
                .filter(Boolean).join(' ').toLowerCase();

            return words.every(w => haystack.includes(w));
        },

        get listFiltersActive() {
            return this.activeFilterCount > 0 || this.dueFilter !== 'all'
                || this.listSearchInput !== '' || this.assignedOnly || this.showTeam || this.auditOnly;
        },

        resetListFilters() {
            this.clearAllFacets();
            this.dueFilter = 'all';
            this.listSearchInput = '';
            this.listSearch = '';
            this.assignedOnly = false;
            this.showTeam = false;
            this.auditOnly = false;
            this.afterFilterChange();
        },

        /**
         * Тумблер «Задачи бухгалтеров».
         *
         * Выключая, снимаем отбор по исполнителю: колонка с воронкой уезжает вместе с
         * чужими строками, и оставленный в ней фильтр молча прятал бы свои же задачи,
         * а снять его было бы негде.
         */
        async toggleTeam() {
            if (this.teamLoading) return;
            // Включаем, только когда строки уже есть: иначе тумблер горел бы над списком,
            // в котором чужих задач нет, и это читалось бы как «у бухгалтеров всё сделано».
            if (!this.showTeam && !this.teamLoaded && !(await this.loadTeam())) return;
            this.showTeam = !this.showTeam && this.teamRows.length > 0;
            if (!this.showTeam && this.filters.doer.length) this.filters.doer = [];
            this.afterFilterChange();
        },

        /**
         * Задачи бухгалтеров с сервера, один раз за открытие страницы. Возвращает false,
         * если не вышло (причину человек уже увидел). Полей у строк меньше, чем у своих:
         * ни времени, ни документов, ни подпунктов, по чужой задаче видна только стадия.
         * _seq продолжает нумерацию своих, чтобы сортировка была общей.
         */
        async loadTeam() {
            this.teamLoading = true;
            const data = await this.getJson('{{ route('buhtasks.team') }}');
            this.teamLoading = false;
            if (!data) return false;

            const base = this.tasks.reduce((m, t) => Math.max(m, t._seq ?? -1), -1) + 1;
            this.teamRows = (data.teamTasks || []).map((t, i) => ({
                ...t,
                is_team: true,
                loading: false,
                elapsed_seconds: null,
                children: [],
                documents: [],
                _seq: base + i,
            }));
            this.teamMembers = data.teamMembers || [];
            this.teamLoaded = true;
            this.applySort(); // если список уже отсортирован, чужие строки встают по тому же правилу
            return true;
        },

        /** Вкладка «Выполненные» с сервера, один раз за открытие страницы. */
        async loadCompleted() {
            if (this.completedLoaded || this.completedLoading) return;
            this.completedLoading = true;
            const data = await this.getJson('{{ route('buhtasks.completed') }}');
            this.completedLoading = false;
            if (!data) return;
            // Закрытое за время загрузки уже пришло с сервера: сверху ничего не дописываем.
            this.completed = data.completed || [];
            this.completedLoaded = true;
        },

        /** Сколько активных задач мне поручили — цифра на кнопке фильтра. */
        get assignedToMeCount() {
            return this.tasks.filter(t => t.status !== 'completed' && t.assigned_by_name).length;
        },

        // Счётчики срочности: для кнопок фильтра и заголовков групп. Считаем по активным
        // задачам с учётом остальных фильтров, но БЕЗ фильтра по сроку — иначе цифра на
        // кнопке зависела бы от неё самой и обнулялась после нажатия.
        get dueCounts() {
            const c = { all: 0, overdue: 0, today: 0, rest: 0 };
            for (const t of this.listSource) {
                if (t.status === 'completed') continue;
                if (!this.matchesFacets(t) || !this.matchesSearch(t) || !this.matchesAssigned(t)) continue;
                c.all++;
                const u = this.urgency(t);
                if (u === 'overdue') c.overdue++;
                else if (u === 'today') c.today++;
                else c.rest++;
            }
            return c;
        },

        get dueChips() {
            const c = this.dueCounts;
            return [
                // Цвет только у нажатой кнопки: пока фильтр выключен, кнопка нейтральная и
                // не притворяется предупреждением. Так видно, включён фильтр или нет.
                {
                    v: 'overdue', label: 'Просрочено', count: c.overdue,
                    activeClass: 'bg-red-600 text-white border-red-600',
                    idleClass:   'bg-white text-slate-600 border-slate-200 hover:bg-slate-50',
                    emptyClass:  'bg-white text-slate-400 border-slate-200',
                },
                {
                    v: 'today', label: 'Сегодня', count: c.today,
                    activeClass: 'bg-orange-500 text-white border-orange-500',
                    idleClass:   'bg-white text-slate-600 border-slate-200 hover:bg-slate-50',
                    emptyClass:  'bg-white text-slate-400 border-slate-200',
                },
            ];
        },

        // Группировка списка: просрочка и «сегодня» выносятся наверх отдельными пачками,
        // остальное идёт следом одним куском. Считаем поверх уже отобранного среза
        // (visibleTasks), чтобы не потерять подгрузку по 20 строк.
        /**
         * Группы по компаниям: вид с включённым тумблером «Задачи бухгалтеров».
         *
         * Там список читают по компании («что осталось по Ромашке»), а не по срочности,
         * поэтому заголовками идут компании. Итог в заголовке считаем по всему отобранному
         * списку, а строки берём из видимого среза: прокрутка догружает их в ту же группу.
         */
        get groupedByClient() {
            const clientKey = (task) => task.client_id == null ? '' : String(task.client_id);

            const totals = new Map();
            for (const row of this.filteredRows) {
                const k = clientKey(row.task);
                totals.set(k, (totals.get(k) || 0) + 1);
            }

            const groups = [], byKey = new Map();
            for (const row of this.visibleTasks) {
                const k = clientKey(row.task);
                if (!byKey.has(k)) {
                    const group = {
                        key: 'client_' + k,
                        label: row.task.client_name || 'Без компании',
                        total: totals.get(k) || 0,
                        headClass: 'bg-slate-50 text-slate-600',
                        items: [],
                    };
                    byKey.set(k, group);
                    groups.push(group);
                }
                byKey.get(k).items.push(row);
            }
            return groups;
        },

        get groupedTasks() {
            // «Только автоаудит»: задачи прячем, вопросы рисуются своей группой выше.
            if (this.auditOnly) return [];
            if (this.showTeam) return this.groupedByClient;

            const overdue = [], today = [], rest = [];
            for (const row of this.visibleTasks) {
                const u = this.urgency(row.task);
                if (u === 'overdue') overdue.push(row);
                else if (u === 'today') today.push(row);
                else rest.push(row);
            }

            const counts = this.dueCounts;
            const groups = [];
            if (overdue.length) groups.push({ key: 'overdue', label: 'Просрочено', total: counts.overdue, headClass: 'bg-red-50/70 text-red-700', items: overdue });
            if (today.length)   groups.push({ key: 'today',   label: 'Сегодня',    total: counts.today,   headClass: 'bg-orange-50/70 text-orange-700', items: today });
            if (rest.length) {
                // Заголовок «Остальные» нужен только как граница после горящего;
                // если ничего не горит — список остаётся плоским, без лишнего шума.
                const hot = overdue.length > 0 || today.length > 0;
                groups.push({ key: 'rest', label: hot ? 'Остальные' : null, total: counts.rest, headClass: 'bg-slate-50 text-slate-500', items: rest });
            }
            return groups;
        },

        // Матрица вкладки «Чеклист»: строки — компании, столбцы — задачи, ячейка — статус (только чтение).
        // done = выполнено (зелёная галочка), review = на проверке (синий), progress = начато, но не закрыто (жёлтый),
        // none = задача есть, но не начата (пусто). Если у компании нет такой задачи — ячейка отсутствует.
        get checklistData() {
            // Мемоизация: геттер читается из тысяч ячеек (5 x-if каждая) — без кэша это
            // тысячи полных проходов по задачам. Пересчёт только при смене фильтров/состава/статусов.
            // Чеклист не зависит от фильтра по компаниям (компании — это строки матрицы).
            const key = this.checklistFilter.group + '|' + this.checklistFilter.period
                + '|' + this.tasks.length + '|' + this._taskVer;
            if (checklistCache.key === key) return checklistCache.data;

            const companyMap = {};
            const colMap = {};
            const cells = {};
            const rank = { none: 0, done: 1, review: 2, progress: 3 };
            this.tasks.filter(t => this.matchesChecklistFilter(t)).forEach(t => {
                const cid = String(t.client_id ?? t.client_name);
                if (!companyMap[cid]) companyMap[cid] = { id: cid, name: t.client_name || '—' };
                // Филиальные задачи — отдельный столбец на каждый НО (name + филиал).
                const key = t.branch_label ? (t.name + ' · ' + t.branch_label) : t.name;
                if (!colMap[key]) colMap[key] = { key, label: key, count: 0 };
                colMap[key].count++;
                let cat;
                if (t.status === 'completed')   cat = 'done';
                else if (t.status === 'pending') cat = 'none';
                else if (t.status === 'review')  cat = 'review';
                else                             cat = 'progress';
                if (!cells[cid]) cells[cid] = {};
                const prev = cells[cid][key];
                cells[cid][key] = (!prev || rank[cat] > rank[prev]) ? cat : prev;
            });
            // Высота шапки под самое длинное название: при −45° вертикальная проекция
            // текста = длина/√2. ~6.2px на символ при 12px шрифте; ограничиваем разумным диапазоном.
            const maxLen = Object.values(colMap).reduce((m, c) => Math.max(m, c.label.length), 0);
            const headerHeight = Math.min(340, Math.max(96, Math.round(maxLen * 6.2 / 1.414) + 24));
            const data = {
                companies: Object.values(companyMap).sort((a, b) => a.name.localeCompare(b.name, 'ru')),
                cols: Object.values(colMap).sort((a, b) => b.count - a.count || a.label.localeCompare(b.label, 'ru')),
                cells,
                headerHeight,
            };
            checklistCache = { key, data };
            return data;
        },

        // Совпадает ли задача с активными фильтрами чеклиста (группа + период, совместно/AND).
        matchesChecklistFilter(t) {
            const f = this.checklistFilter;
            if (f.group  && (t.service_group   || '') !== f.group)  return false;
            if (f.period && (t.reporting_period || '') !== f.period) return false;
            return true;
        },

        // Доступные значения для выпадающих фильтров (из всех задач, без учёта текущего фильтра).
        get checklistGroups() {
            const s = new Set();
            this.tasks.forEach(t => { if (t.service_group) s.add(t.service_group); });
            return [...s].sort((a, b) => a.localeCompare(b, 'ru'));
        },
        get checklistPeriods() {
            const s = new Set();
            this.tasks.forEach(t => { if (t.reporting_period) s.add(t.reporting_period); });
            return [...s].sort((a, b) => a.localeCompare(b, 'ru'));
        },
        openTaskModal(idx) {
            this.taskModalIdx = idx;
        },

        // Ссылка ?open=planned-ID или adhoc-ID (из таймера в шапке): сразу открываем карточку
        // задачи, чтобы не искать её в списке. Метку из адреса убираем, иначе карточка
        // открывалась бы снова при каждом обновлении страницы.
        openTaskFromUrl() {
            const params = new URLSearchParams(location.search);
            const m = /^(planned|adhoc)-(\d+)$/.exec(params.get('open') || '');
            if (!m) return;

            params.delete('open');
            const qs = params.toString();
            window.history.replaceState(null, '', qs ? location.pathname + '?' + qs : location.pathname);

            const id = Number(m[2]);
            const idx = this.tasks.findIndex(t => t.type === m[1]
                && (m[1] === 'adhoc' ? t.adhoc_id === id : t.log_id === id));
            if (idx !== -1) this.openTaskModal(idx);
        },

        closeTaskModal() {
            this.taskModalIdx = null;
        },

        async ensureChildLog(taskIdx, cidx) {
            const task = this.tasks[taskIdx];
            const child = task.children[cidx];
            if (child.log_id) return child.log_id;

            const data = await this.post('/buhtasks/logs', {
                client_id:        task.client_id,
                estimate_item_id: child.id,
                year:             task.year,
                month:            task.month,
                due_date:         task.slot, // weekly → дата вхождения, иначе null
            });
            if (!data.success) return null;
            task.children[cidx] = { ...task.children[cidx], log_id: data.log.id };
            return data.log.id;
        },

        async toggleChild(taskIdx, cidx) {
            const task = this.tasks[taskIdx];
            const child = task.children[cidx];
            if (child.loading || child.status === 'review') return;

            task.children[cidx] = { ...child, loading: true };

            // У внеплановых подпункт — просто галочка в самой задаче: ни лога, ни таймера,
            // ни документа. Поэтому отдельный запрос, а не цепочка ensureLog/start/complete.
            if (task.type === 'adhoc') {
                const data = await this.post(`/buhtasks/adhoc/${task.adhoc_id}/checklist`, {
                    index: cidx,
                    done:  child.status !== 'completed',
                });
                task.children = data.success
                    ? data.children.map(c => ({ ...c, loading: false }))
                    : task.children.map((c, i) => (i === cidx ? { ...c, loading: false } : c));
                this._taskVer++;
                return;
            }

            if (child.status === 'completed') {
                const data = await this.post(`/buhtasks/logs/${child.log_id}/reset`);
                task.children[cidx] = data.success
                    ? { ...task.children[cidx], loading: false, status: data.log.status, review_comment: data.log.review_comment ?? null }
                    : { ...task.children[cidx], loading: false };
                return;
            }

            const logId = await this.ensureChildLog(taskIdx, cidx);
            if (!logId) { task.children[cidx] = { ...task.children[cidx], loading: false }; return; }

            if (task.children[cidx].status === 'pending' || task.children[cidx].status === 'rework') {
                await this.post(`/buhtasks/logs/${logId}/start`);
            }
            const data = await this.post(`/buhtasks/logs/${logId}/complete`);
            task.children[cidx] = data.success
                ? { ...task.children[cidx], loading: false, status: data.log.status, review_comment: data.log.review_comment ?? null }
                : { ...task.children[cidx], loading: false };
            if (!data.success && data.requires_document) {
                this.docRequiredModal = { show: true, taskIdx };
            }
        },

        async updateRootQuantity(taskIdx, rawValue) {
            const task = this.tasks[taskIdx];
            const value = rawValue === '' ? null : Math.max(0, parseInt(rawValue, 10) || 0);

            const logId = await this.ensureLog(taskIdx);
            if (!logId) return;

            const data = await this.post(`/buhtasks/logs/${logId}/quantity`, { actual_quantity: value });
            if (data.success) {
                this.patch(taskIdx, { actual_quantity: data.log.actual_quantity });
            }
        },

        // Документы можно менять, пока задача у сотрудника (не закрыта, не на проверке, не чужая review-строка)
        canEditDocs(task) {
            return !task.review_for_head && !['completed', 'review'].includes(task.status);
        },

        // Выбранные файлы (можно несколько сразу) загружаются немедленно, по одному —
        // каждый успешный сразу появляется в списке документов задачи.
        async selectRootDocument(taskIdx, event) {
            const files = Array.from(event.target.files || []);
            event.target.value = '';
            if (!files.length) return;
            const task = this.tasks[taskIdx];
            if ((task.documents || []).length + files.length > 10) {
                alert('Не больше 10 документов на задачу');
                return;
            }

            // Внеплановая задача грузит документ прямо в себя; плановая — через лог.
            let docUrl;
            if (task.type === 'adhoc') {
                docUrl = `/buhtasks/adhoc/${task.adhoc_id}/document`;
            } else {
                const logId = await this.ensureLog(taskIdx);
                if (!logId) return;
                docUrl = `/buhtasks/logs/${logId}/document`;
            }

            this.patch(taskIdx, { doc_uploading: true });
            for (const file of files) {
                const fd = new FormData();
                fd.append('file', file);
                const data = await this.postForm(
                    docUrl, fd,
                    'Обновите страницу и проверьте, приложился ли документ.',
                );
                if (data.success) {
                    this.patch(taskIdx, { documents: data.log.documents });
                } else {
                    if (data.message) alert(data.message);
                    break;
                }
            }
            this.patch(taskIdx, { doc_uploading: false });
        },

        // Удаление прикреплённого документа задачи (пока не закрыта/не на проверке)
        async deleteRootDocument(taskIdx, docId) {
            const task = this.tasks[taskIdx];
            const url = task.type === 'adhoc'
                ? `/buhtasks/adhoc/${task.adhoc_id}/documents/${docId}/delete`
                : `/buhtasks/logs/${task.log_id}/documents/${docId}/delete`;
            const data = await this.post(url);
            if (data.success) {
                this.patch(taskIdx, { documents: data.log.documents });
            } else if (data.message) {
                alert(data.message);
            }
        },

        async deleteChildDocument(taskIdx, cidx, docId) {
            const task = this.tasks[taskIdx];
            const child = task.children[cidx];
            if (!child.log_id) return;
            const data = await this.post(`/buhtasks/logs/${child.log_id}/documents/${docId}/delete`);
            if (data.success) {
                task.children[cidx] = { ...child, documents: data.log.documents };
            } else if (data.message) {
                alert(data.message);
            }
        },

        async selectChildDocument(taskIdx, cidx, event) {
            const files = Array.from(event.target.files || []);
            event.target.value = '';
            if (!files.length) return;
            const task = this.tasks[taskIdx];
            if ((task.children[cidx].documents || []).length + files.length > 10) {
                alert('Не больше 10 документов на задачу');
                return;
            }

            const logId = await this.ensureChildLog(taskIdx, cidx);
            if (!logId) return;

            task.children[cidx] = { ...task.children[cidx], doc_uploading: true };
            for (const file of files) {
                const fd = new FormData();
                fd.append('file', file);
                const data = await this.postForm(
                    `/buhtasks/logs/${logId}/document`, fd,
                    'Обновите страницу и проверьте, приложился ли документ.',
                );
                if (data.success) {
                    task.children[cidx] = { ...task.children[cidx], documents: data.log.documents };
                } else {
                    if (data.message) alert(data.message);
                    break;
                }
            }
            task.children[cidx] = { ...task.children[cidx], doc_uploading: false };
        },

        // Сортировка колонок: клик переключает asc → desc → исходный порядок.
        // field: 'due' — по сроку (колонка «Периодичность»), 'period' — по отчётному периоду.
        // Переключение на другую колонку начинает с asc.
        toggleSort(field) {
            if (this.sortBy !== field) {
                this.sortBy = field;
                this.sortDir = 'asc';
            } else {
                this.sortDir = this.sortDir === 'asc' ? 'desc' : (this.sortDir === 'desc' ? null : 'asc');
                if (!this.sortDir) this.sortBy = null;
            }
            this.applySort();
        },
        applySort() {
            const bySeq = (a, b) => a._seq - b._seq;
            if (!this.sortDir || !this.sortBy) {
                this.tasks = [...this.tasks].sort(bySeq);
                this.teamRows = [...this.teamRows].sort(bySeq);
                return;
            }
            const mult = this.sortDir === 'desc' ? -1 : 1;
            // Сортируем по сроку напрямую; отчётный период — тоже по сроку (метка периода
            // монотонна по due_date), так одинаковые периоды идут подряд и хронологично.
            // Чужие строки сортируем тем же правилом: в общем списке они идут вперемешку
            // со своими, и порядок должен быть один на всех.
            const byField = (a, b) => {
                const av = a.due_date, bv = b.due_date;
                if (!av && !bv) return bySeq(a, b); // обе без срока — сохраняем порядок
                if (!av) return 1;  // без срока — всегда в конец
                if (!bv) return -1;
                if (av === bv) return bySeq(a, b);
                return (av < bv ? -1 : 1) * mult;
            };
            this.tasks = [...this.tasks].sort(byField);
            this.teamRows = [...this.teamRows].sort(byField);
        },
        // ─── Вопросы автоаудита ───────────────────────────────────────────────

        /**
         * Вопросы в списке: только при нажатой кнопке «Автоаудит», и тогда вместо задач.
         * Слушаются поиска и воронки «Компания». Остальные отборы (срок, «Поручено мне»,
         * воронки по задаче и стадии) про задачи, на вопросы они не действуют: иначе нажатое
         * «Просрочено» молча давало бы пустой экран.
         */
        get auditRows() {
            if (!this.auditOnly) return [];

            const words = this.listSearch.toLowerCase().split(/\s+/).filter(Boolean);
            const clients = this.filters.client || [];

            return this.auditQuestions.filter(q => {
                if (clients.length && !clients.includes(String(q.client_id))) return false;
                const haystack = [q.client_name, q.period_label, q.outcome_label, ...q.rules].join(' ').toLowerCase();
                return words.every(w => haystack.includes(w));
            });
        },

        /** «Не совпало: Налоговая база…», «Нет документа: Отчёт по ЕН». */
        auditTitle(q) {
            return q.outcome_label + (q.subject ? ': ' + q.subject : '');
        },

        auditDays(q) {
            if (q.days === 0) return 'ждёт ответа с сегодня';
            const n = q.days, m10 = n % 10, m100 = n % 100;
            const word = m10 === 1 && m100 !== 11 ? 'день' : (m10 >= 2 && m10 <= 4 && (m100 < 10 || m100 >= 20) ? 'дня' : 'дней');
            return 'ждёт ответа ' + n + ' ' + word;
        },

        auditMoney(v) {
            return v === null || v === undefined ? '' : Number(v).toLocaleString('ru-RU', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
        },

        openAuditQuestion(q) {
            this.auditModal = { show: true, q, mode: 'explain', body: '', target: null, saving: false, error: '' };
        },

        closeAuditQuestion() {
            this.auditModal = { show: false, q: null, mode: 'explain', body: '', target: null, saving: false, error: '' };
        },

        /**
         * Документы вопроса по видам, в порядке строки: ОСВ, отчёт, форма 161. Если отчёт
         * сдают несколько филиалов, у группы есть сумма: именно она сверяется с ОСВ.
         */
        auditGroups(q) {
            const groups = [];
            for (const src of q.sources) {
                let g = groups.find(x => x.label === src.label);
                if (!g) groups.push(g = { label: src.label, rows: [], sum: null, caption: '' });
                g.rows.push(src);
            }
            const branched = groups.filter(g => g.rows.some(s => s.branch));
            for (const g of groups) {
                const n = new Set(g.rows.filter(s => s.branch).map(s => s.branch)).size;
                if (n > 1) {
                    g.caption = n + ' ' + (n < 5 ? 'филиала' : 'филиалов') + ', считаем вместе';
                    // Сумма только по полному набору: без формы одного филиала она вводит в заблуждение.
                    const known = g.rows.every(s => s.value !== null && s.value !== undefined);
                    g.sum = known ? g.rows.reduce((sum, s) => sum + Number(s.value), 0) : null;
                } else if (branched.length && g.label === 'ОСВ') {
                    g.caption = 'одна на компанию';
                }
            }
            return groups;
        },

        /** Документ в винительном падеже: «не приложили форму 161». */
        auditDocName(label) {
            return { 'Форма 161': 'форму 161', 'Отчёт по ЕН': 'отчёт по ЕН', 'Отчёт по НДС': 'отчёт по НДС', 'Реестр ЭСФ': 'реестр ЭСФ', 'ОСВ': 'ОСВ' }[label] || label;
        },

        /**
         * Первая фраза окна: что случилось и что с этим делать. Без канцелярита: человек
         * должен понять с одного прочтения, нужно ли ему что-то прикладывать.
         */
        auditHeadline(q) {
            const lacking = q.sources.filter(s => s.branch && s.side !== 'osv' && !s.url && !s.replaced);
            if (lacking.length) {
                const doc = this.auditDocName(lacking[0].label);
                const who = lacking.length > 1
                    ? 'филиалов ' + lacking.map(s => '«' + s.branch + '»').join(', ')
                    : 'филиала «' + lacking[0].branch + '»';
                return lacking.some(s => s.action === 'attach')
                    ? 'Похоже, не приложили ' + doc + ' ' + who + '. Добавьте файл кнопкой «Приложить», и после следующей проверки вопрос закроется сам.'
                    : 'Не хватает ' + ({ 'Форма 161': 'формы 161', 'Отчёт по ЕН': 'отчёта по ЕН' }[lacking[0].label] || lacking[0].label) + ' ' + who + ', здесь её не приложить. Если всё в порядке, напишите пару слов, руководитель увидит.';
            }
            if (q.outcome === 'mismatch' && q.sheet_only) {
                return 'В ОСВ на конец месяца есть остатки, которых быть не должно: ' + q.reason
                    + '. Исправьте в учёте и замените файл ОСВ. Если остаток верный, напишите, откуда он.';
            }
            if (q.outcome === 'mismatch') {
                const diff = Number(q.left_value) - Number(q.right_value);
                const left = q.left_label === 'Отчёт по НДС' ? 'отчёте по НДС' : 'ОСВ';
                return 'Суммы не сходятся: в ' + left + ' на ' + this.auditMoney(Math.abs(diff)) + (diff > 0 ? ' больше' : ' меньше')
                    + (q.advice ? '. ' + q.advice : '')
                    + '. Если приложили не тот файл, замените его. Если всё верно, напишите, откуда разница.';
            }
            if (q.outcome === 'missing_document') {
                const missing = q.sources.filter(s => !s.url && !s.replaced && !s.note);
                const docs = [...new Set(missing.map(s => this.auditDocName(s.label)))].join(', ') || 'документ';
                return missing.some(s => s.action === 'attach')
                    ? 'Похоже, не приложили ' + docs + '. Добавьте файл кнопкой «Приложить», и после следующей проверки вопрос закроется сам.'
                    : 'Похоже, не приложили ' + docs + '. Если документа и не должно быть, напишите почему.';
            }
            return {
                wrong_document: 'В задаче лежит не тот документ. Замените его на нужный.',
                wrong_period: 'Файл за другой период. Замените его на файл за нужный месяц.',
                unreadable: 'Файл не открывается. Приложите его ещё раз кнопкой «Заменить».',
            }[q.outcome] || q.outcome_label;
        },

        auditAnswerHint(q) {
            const fix = q.sources.some(s => s.action === 'replace') ? 'Приложили не тот файл? Нажмите «Заменить» рядом с ним. ' : '';
            return fix + (q.outcome === 'mismatch'
                ? 'Если с документами всё в порядке, просто напишите, откуда разница.'
                : 'Если всё в порядке, просто напишите, как было на самом деле.');
        },

        /** Подпись второго числа: у филиалов это их сумма, а не один документ. */
        auditRightLabel(q) {
            return q.sources.some(s => s.branch && s.side !== 'osv') ? 'Сумма филиалов' : (q.right_label || 'Документ');
        },

        /** «Заменить» или «Приложить» у строки документа: дальше выбор файла. */
        auditPick(src) {
            const m = this.auditModal;
            m.target = src;
            m.mode = 'fix';
            m.error = '';
            if (this.$refs.auditFile) this.$refs.auditFile.value = '';
        },

        auditCancelFix() {
            const m = this.auditModal;
            m.target = null;
            m.mode = 'explain';
            m.error = '';
        },

        auditFixTitle() {
            const t = this.auditModal.target;
            if (!t) return '';
            const where = t.label + (t.branch ? ', филиал «' + t.branch + '»' : '');
            return t.action === 'replace'
                ? 'Заменить «' + t.name + '» (' + where + ') на новый файл:'
                : 'Приложить файл в задачу (' + where + '):';
        },

        /** Ответ ушёл: вопрос пропадает из списка, пока руководитель не решит или прогон не покажет новое. */
        async submitAuditQuestion() {
            const m = this.auditModal;
            // Второй клик, пока первый ещё отправляется: кнопка гаснет не мгновенно.
            if (m.saving) return;
            m.error = '';
            let data;

            if (m.mode === 'fix') {
                const file = this.$refs.auditFile?.files?.[0];
                if (!file) { m.error = 'Выберите файл'; return; }
                const fd = new FormData();
                fd.append('result_id', m.q.result_id);
                fd.append('log_id', m.target.log_id);
                if (m.target.document_id) fd.append('document_id', m.target.document_id);
                fd.append('file', file);
                m.saving = true;
                data = await this.postForm(`/buhtasks/audit-questions/${m.q.id}/fix`, fd, 'Обновите страницу и проверьте, приложился ли файл.');
            } else {
                if (!m.body.trim()) { m.error = 'Напишите объяснение'; return; }
                m.saving = true;
                data = await this.post(`/buhtasks/audit-questions/${m.q.id}/explain`, { result_id: m.q.result_id, body: m.body });
            }

            m.saving = false;

            if (!data.success) {
                m.error = data.message || Object.values(data.errors || {})[0]?.[0] || 'Не удалось отправить, попробуйте ещё раз';
                return;
            }

            // Вместе с этим вопросом уходят те, где был тот же файл: их тоже проверит прогон.
            const gone = [m.q.id, ...(data.also_fixed || [])];
            this.auditQuestions = this.auditQuestions.filter(q => !gone.includes(q.id));
            if (this.auditQuestions.length === 0) this.auditOnly = false;
            this.closeAuditQuestion();
        },

        get visibleCount() {
            // Считаем только активные строки (без выполненных) — как их и рисует visibleTasks,
            // иначе сентинел бесконечной прокрутки не «догрузит» до реального конца списка.
            return this.filteredRows.length;
        },

        /**
         * Весь отфильтрованный список в порядке показа: пары { task, idx }.
         *
         * idx это индекс задачи в this.tasks, по нему работают кнопки строки. У чужих строк
         * он −1: действий по ним нет, и попытка что-то сделать не должна попасть в чужую
         * задачу по случайному совпадению номера.
         *
         * Мемоизируем: отбор на паре тысяч строк стоит заметно, а геттер дёргается на
         * каждую перерисовку. _taskVer в ключе — при закрытии задачи (status → completed)
         * она сразу пропадает из активного списка, и кэш надо пересобрать.
         */
        get filteredRows() {
            const key = JSON.stringify(this.filters) + '|' + this.dueFilter + '|' + this.listSearch
                + '|' + this.assignedOnly + '|' + this.showTeam + '|' + this.sortBy + '|' + this.sortDir
                + '|' + this.tasks.length + '|' + this.teamRows.length + '|' + this._taskVer;
            if (filteredCache.key !== key) {
                const rows = [];
                const take = (task) => task.status !== 'completed' // выполненные — только во вкладке «Выполненные»
                    && this.matchesFacets(task) && this.matchesDue(task)
                    && this.matchesSearch(task) && this.matchesAssigned(task);

                for (let i = 0; i < this.tasks.length; i++) {
                    if (take(this.tasks[i])) rows.push({ task: this.tasks[i], idx: i });
                }
                if (this.showTeam) {
                    for (const task of this.teamRows) {
                        if (take(task)) rows.push({ task, idx: -1 });
                    }
                }

                // Порядок по умолчанию — горящее наверх. Без этого группы «Просрочено» и
                // «Сегодня» собирали бы только то, что случайно попало в первые 20 строк:
                // с сервера задачи приходят по компаниям, и просрочка может лежать в конце.
                // Остальное по сроку, ближайшее выше, без срока в конце (03.12.2026): раньше
                // оно шло по компаниям, и задача на завтра оказывалась под задачей на конец
                // месяца. Свою сортировку (клик по заголовку) не трогаем — массивы уже отсортированы.
                if (!this.sortBy) {
                    const rank = (t) => { const u = this.urgency(t); return u === 'overdue' ? 0 : u === 'today' ? 1 : 2; };
                    rows.sort((a, b) => {
                        const ta = a.task, tb = b.task;
                        // С включённым тумблером список читают по компаниям, поэтому сначала
                        // собираем строки компании вместе, а горящее поднимаем уже внутри неё.
                        if (this.showTeam) {
                            const ca = ta.client_name || '', cb = tb.client_name || '';
                            if (ca !== cb) return ca.localeCompare(cb, 'ru');
                        }
                        const diff = rank(ta) - rank(tb);
                        if (diff !== 0) return diff;
                        // Внутри группы по сроку, ближайший выше; без срока в конец.
                        if (ta.due_date !== tb.due_date) {
                            if (!ta.due_date) return 1;
                            if (!tb.due_date) return -1;
                            return ta.due_date < tb.due_date ? -1 : 1;
                        }
                        return ta._seq - tb._seq;
                    });
                }

                filteredCache = { key, list: rows };
            }
            return filteredCache.list;
        },

        // Окно бесконечной прокрутки: первые visibleLimit строк отобранного списка.
        // Рендерим ТОЛЬКО этот срез (x-for по нему), а не все 300 строк — иначе Alpine
        // поднимал бы реактивность на каждую задачу и лагал при загрузке/сортировке.
        // Срез тоже кэшируем: геттер возвращает один и тот же массив, пока ничего не менялось.
        get visibleTasks() {
            const rows = this.filteredRows;
            const key = filteredCache.key + '|' + this.visibleLimit;
            if (visibleCache.key !== key) {
                visibleCache = { key, list: rows.slice(0, this.visibleLimit) };
            }
            return visibleCache.list;
        },
        loadMore() {
            if (this.visibleLimit < this.visibleCount) this.visibleLimit += 20;
        },
        _initInfiniteScroll() {
            if (typeof IntersectionObserver === 'undefined') return;
            this._io = new IntersectionObserver((entries) => {
                if (!entries.some(e => e.isIntersecting)) return;
                // «Только автоаудит»: задач на экране нет, догружать их незачем. Иначе в фоне
                // догрузился бы весь список и нарисовался разом, когда кнопку отожмут.
                if (this.auditOnly) return;
                if (this.visibleLimit >= this.visibleCount) return;
                this.loadMore();
                // Сентинел мог остаться в зоне видимости после дорисовки —
                // переподписываемся, чтобы получить свежий колбэк и продолжить.
                this.$nextTick(() => {
                    const s = this.$refs.loadMore;
                    if (s) { this._io.unobserve(s); this._io.observe(s); }
                });
            }, { rootMargin: '400px' });
            if (this.$refs.loadMore) this._io.observe(this.$refs.loadMore);
        },

        // === Фильтры вкладки «Выполненные» ===
        // История за 90 дней целиком лежит на клиенте, поэтому фильтруем локально:
        // ни одного запроса к серверу, результат появляется по мере ввода.
        // Скорость держится на трёх вещах: строка поиска склеивается в запись один раз
        // (_s, ленивое поле), результат мемоизируется по ключу фильтров, и рисуется
        // всегда максимум одна страница (20 строк).

        /** Строка записи для поиска: название + компания + заметка + исполнитель, в нижнем регистре. */
        _completedHaystack(c) {
            if (c._s === undefined) {
                c._s = [c.name, c.client_name, c.employee_comment, c.doer_name, c.force_close_comment]
                    .filter(Boolean).join(' ').toLowerCase();
            }

            return c._s;
        },

        /** Порог даты выполнения для пресета периода: null = без ограничения. */
        _completedPeriodFrom() {
            const days = { today: 0, d7: 6, d30: 29 }[this.completedPeriod];
            if (days === undefined) return null;

            const from = new Date();
            from.setHours(0, 0, 0, 0);
            from.setDate(from.getDate() - days);

            return from;
        },

        get filteredCompleted() {
            const key = [this.completedSearch, this.completedClient, this.completedPeriod,
                this.completedDoer, this.completedWithDoc, this.completed.length].join('|');
            if (completedCache.key === key) {
                return completedCache.list;
            }

            const q    = this.completedSearch.trim().toLowerCase();
            const from = this._completedPeriodFrom();
            const list = this.completed.filter(c => {
                if (this.completedWithDoc && this.docCount(c) === 0) return false;
                if (this.completedClient !== 'all' && String(c.client_id) !== this.completedClient) return false;
                if (this.completedDoer === 'mine' && c.doer_id) return false;
                if (this.completedDoer !== 'all' && this.completedDoer !== 'mine'
                    && String(c.doer_id) !== this.completedDoer) return false;
                if (from && new Date(c.completed_at) < from) return false;
                if (q && !this._completedHaystack(c).includes(q)) return false;

                return true;
            });

            completedCache = { key, list };

            return list;
        },

        /** Компании, реально встречающиеся в истории, со счётчиками — пустых вариантов не предлагаем. */
        get completedClientOptions() {
            const byId = new Map();
            for (const c of this.completed) {
                if (!c.client_id) continue;
                const row = byId.get(c.client_id) || { id: c.client_id, name: c.client_name, count: 0 };
                row.count++;
                byId.set(c.client_id, row);
            }

            return [...byId.values()].sort((a, b) => a.name.localeCompare(b.name, 'ru'));
        },

        /** Исполнители в истории: свои задачи (doer_id пуст) + бухгалтеры. Пусто → селект скрыт. */
        get completedDoerOptions() {
            const byId = new Map();
            for (const c of this.completed) {
                if (!c.doer_id) continue;
                const row = byId.get(c.doer_id) || { id: c.doer_id, name: c.doer_name, count: 0 };
                row.count++;
                byId.set(c.doer_id, row);
            }

            return [...byId.values()].sort((a, b) => (a.name || '').localeCompare(b.name || '', 'ru'));
        },

        get completedMineCount() {
            return this.completed.filter(c => !c.doer_id).length;
        },

        /** Документов у записи (у своих и командных строк поле одно и то же). */
        docCount(c) {
            return (c.documents || []).length;
        },

        get completedWithDocCount() {
            return this.completed.filter(c => this.docCount(c) > 0).length;
        },

        get completedFiltersActive() {
            return this.completedSearch.trim() !== '' || this.completedClient !== 'all'
                || this.completedPeriod !== 'all' || this.completedDoer !== 'all'
                || this.completedWithDoc;
        },

        resetCompletedFilters() {
            this.completedSearch  = '';
            this.completedClient  = 'all';
            this.completedPeriod  = 'all';
            this.completedDoer    = 'all';
            this.completedWithDoc = false;
        },

        // Пагинация вкладки «Выполненные» (по 20) — уже по отфильтрованному набору
        get completedTotalPages() {
            return Math.max(1, Math.ceil(this.filteredCompleted.length / this.completedPerPage));
        },
        get completedPageItems() {
            const start = (this.completedPage - 1) * this.completedPerPage;
            return this.filteredCompleted.slice(start, start + this.completedPerPage);
        },
        openCompleted(c) {
            this.completedItem = c;
        },

        /**
         * Цвет липкой колонки действий.
         *
         * Строка красится полупрозрачными оттенками (bg-red-50/40 и т.п.), а липкой
         * ячейке прозрачность нельзя: под ней проезжают другие колонки. Поэтому здесь
         * те же цвета, но уже смешанные с белым — совпадают со строкой пиксель в пиксель.
         * Меняете палитру строки выше — поменяйте и тут.
         */
        railTone(task) {
            if (task.status === 'completed') return 'bg-[#f9fefc]';   // emerald-50/30

            const level = this.urgency(task);
            if (level === 'overdue') return 'bg-[#fffafa]';           // red-50/40
            if (level === 'today')   return 'bg-[#fffdfa]';           // orange-50/30
            if (level === 'soon')    return 'bg-[#fffefb]';           // amber-50/20

            if (task.status === 'review') return 'bg-[#f9fdff]';      // sky-50/40
            if (task.status === 'rework') return 'bg-[#fff9fa]';      // rose-50/40
            if (task.is_custom)           return 'bg-[#fcfbff]';      // violet-50/30

            return 'bg-white';
        },

        // === Просмотр документа без ухода со страницы ===
        // Показываем PDF (его рисует браузер) и Excel (его разбирает сервер): остальное
        // браузер либо скачает, либо покажет непредсказуемо. Тип определяем по расширению —
        // с сервера приходят только id, имя и ссылка.
        isPdf(doc) {
            return /\.pdf$/i.test(doc?.name || '');
        },
        isSheetDoc(doc) {
            return /\.(xlsx?|xlsm|ods|csv)$/i.test(doc?.name || '');
        },
        isTextDoc(doc) {
            return /\.(txt|log)$/i.test(doc?.name || '');
        },
        canPreviewDoc(doc) {
            return this.isPdf(doc) || this.isSheetDoc(doc) || this.isTextDoc(doc);
        },
        /**
         * Куда ведёт «открыть во вкладке». PDF браузер рисует сам, а таблице нужна
         * наша страница: .xlsx во вкладке он просто скачает.
         */
        docTabUrl(doc) {
            if (!doc?.url) return '#';

            return this.isSheetDoc(doc) ? doc.url + '/sheet/view' : doc.url + '?inline=1';
        },
        /**
         * Клик по имени документа. Ctrl/Cmd/Shift и среднюю кнопку не перехватываем —
         * пусть браузер откроет вкладку сам: ради этого имя и сделано ссылкой.
         */
        openDocFromLink(event, doc) {
            if (event.ctrlKey || event.metaKey || event.shiftKey || event.button !== 0) return;

            event.preventDefault();
            this.openDocViewer(doc);
        },
        openDocViewer(doc) {
            // inline=1 — единственный режим, в котором контроллер отдаёт файл
            // с Content-Disposition: inline (и только для разрешённых типов).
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

        /**
         * Клик по скрепке в строке «Выполненных». Один просматриваемый файл — сразу
         * открываем просмотр (ради этого скрепка и кликабельная). Если файлов несколько
         * или тип не открыть, показываем карточку задачи: там видны имена и можно выбрать.
         */
        openDocFromRow(c) {
            const docs = c.documents || [];
            if (docs.length === 1 && this.canPreviewDoc(docs[0])) {
                this.openDocViewer(docs[0]);

                return;
            }

            this.openCompleted(c);
        },

        // Числитель: выполнено в текущем месяце. Контроллер держит в наборе только закрытые
        // в этом месяце (закрытые в прошлых месяцах из набора убраны), поэтому просто считаем completed.
        get totalCompleted() {
            return this.tasks.filter(t => t.status === 'completed').length;
        },

        // Знаменатель = всё в наборе (просрочка + задачи месяца, выполненные и нет).
        // Совпадает с «Все компании» (там тоже tasks.length).
        get totalTasks() {
            return this.tasks.length;
        },

        get totalProgressPct() {
            const total = this.totalTasks;
            return total ? Math.round(this.totalCompleted / total * 100) : 0;
        },

        // Разница в днях между сроком задачи и сегодня (отриц. = просрочено)
        dueDiffDays(task) {
            if (!task.due_date) return null;
            const today = new Date(); today.setHours(0, 0, 0, 0);
            const due = new Date(task.due_date + 'T00:00:00');
            return Math.round((due - today) / 86400000);
        },

        urgency(task) {
            if (task.status === 'completed' || task.status === 'review') return null;
            const d = this.dueDiffDays(task);
            if (d === null) return null;
            if (d < 0) return 'overdue';
            if (d === 0) return 'today';
            if (d <= 3) return 'soon';
            return null;
        },

        // Срок задачи полной датой: «3.06.2026»
        fmtDue(dateStr) {
            if (!dateStr) return '';
            const d = new Date(dateStr + 'T00:00:00');
            return d.getDate() + '.' + String(d.getMonth() + 1).padStart(2, '0') + '.' + d.getFullYear();
        },

        // За какой период сделана выполненная задача. Дата закрытия отвечает «когда»,
        // а этого мало: отчёт за июль могли сдать 3 августа. Помесячные/квартальные/годовые
        // получают метку словами («за июль»), еженедельные — дату срока, потому что словами
        // периода у них нет и различить вхождения можно только по ней. Внеплановые — пусто.
        periodLabel(c) {
            if (c.reporting_period) return c.reporting_period;
            if (c.due_date) return 'срок ' + this.fmtDue(c.due_date);
            return '';
        },

        // Дата+время выполнения для истории: «3.06.2026, 14:30»
        fmtCompleted(iso) {
            if (!iso) return '';
            const d = new Date(iso);
            const hh = String(d.getHours()).padStart(2, '0');
            const mm = String(d.getMinutes()).padStart(2, '0');
            return d.getDate() + '.' + String(d.getMonth() + 1).padStart(2, '0') + '.' + d.getFullYear() + ', ' + hh + ':' + mm;
        },

        init() {
            const clientNow = Math.floor(Date.now() / 1000);
            this.tasks = this.tasks.map(t =>
                t.status === 'running' ? { ...t, client_resumed_at: clientNow } : t
            );
            this.ticker = setInterval(() => { this.now = Math.floor(Date.now() / 1000); }, 1000);

            // Паузу или завершение нажали в шапке: показываем это и на строке задачи.
            window.addEventListener('kubik-clock-updated', (e) => this.applyClockLogs([e.detail]));

            this.openTaskFromUrl();

            // Печать не должна ждать пересчёта: отбор запускаем, когда человек
            // остановился. Задержка маленькая, на глаз она читается как «мгновенно».
            this.$watch('listSearchInput', (value) => {
                clearTimeout(this._searchTimer);
                this._searchTimer = setTimeout(() => { this.listSearch = value; }, 200);
            });

            // Пришли из уведомления о вопросах автоаудита (?audit=1): сразу показываем только их.
            if (new URLSearchParams(location.search).get('audit') === '1' && this.auditQuestions.length > 0) {
                this.auditOnly = true;
            }

            // Бесконечная прокрутка: при смене фильтра/сортировки начинаем показ заново с 20.
            ['dueFilter', 'listSearch', 'assignedOnly', 'showTeam', 'sortDir', 'sortBy', 'auditOnly']
                .forEach(f => this.$watch(f, () => { this.visibleLimit = 20; }));

            // Ссылка с отбором сильнее памяти браузера: пришли по ней — показываем ровно
            // то, что в ней написано, и запомненный свой срез не подмешиваем.
            const restoreFilters = () => {
                if (!this._readListFiltersFromUrl()) {
                    this._restoreListFilters();
                    // Адрес всегда описывает то, что на экране: иначе скопированная ссылка
                    // отдала бы коллеге чистый список вместо того же среза.
                    this._syncListFiltersToUrl();
                }

                // Отбор кнопками над таблицей запоминается и попадает в адрес так же, как
                // выбранное в воронках (там этим занимается afterFilterChange).
                ['dueFilter', 'assignedOnly', 'showTeam'].forEach(f => this.$watch(f, () => {
                    this._saveListFilters();
                    this._syncListFiltersToUrl();
                }));
            };
            // Тумблер был включён (в ссылке или в памяти): строки бухгалтеров нужны раньше
            // остального отбора, от них зависит, какие значения воронок живые. Список
            // при этом уже на экране, своё человек видит сразу.
            if (this.hasTeam && this._teamWanted()) {
                this.loadTeam().then(restoreFilters);
            } else {
                restoreFilters();
            }

            // «Выполненные» грузим при первом заходе на вкладку.
            this.$watch('viewMode', (mode) => { if (mode === 'completed') this.loadCompleted(); });
            // Поиск в память не пишем (см. _saveListFilters), но в ссылке он нужен.
            this.$watch('listSearch', () => this._syncListFiltersToUrl());
            // Счётчики в открытом меню считаются от остального отбора — держим их свежими.
            this.$watch('filterSearch', () => this.refreshMenuOptions());

            // «/» ставит курсор в поиск, Esc его чистит (обработчик на самом поле).
            // Не перехватываем клавишу, когда человек уже печатает в поле или в модалке.
            this._onKey = (e) => {
                if (e.key !== '/' || e.ctrlKey || e.metaKey || e.altKey) return;
                if (this.viewMode !== 'list') return;
                const el = document.activeElement;
                if (el && (el.tagName === 'INPUT' || el.tagName === 'TEXTAREA' || el.isContentEditable)) return;
                e.preventDefault();
                this.$refs.listSearch?.focus();
            };
            window.addEventListener('keydown', this._onKey);

            // Смена любого фильтра «Выполненных» возвращает на первую страницу — иначе
            // при сузившемся списке пользователь оказывается на пустой странице.
            ['completedSearch', 'completedClient', 'completedPeriod', 'completedDoer', 'completedWithDoc']
                .forEach(f => this.$watch(f, () => { this.completedPage = 1; }));
            this.$nextTick(() => this._initInfiniteScroll());
        },

        destroy() {
            clearInterval(this.ticker);
            this._io?.disconnect();
            if (this._onKey) window.removeEventListener('keydown', this._onKey);
        },

        // Память фильтров списка: у каждого свой привычный срез, и выставлять его заново
        // после каждой перезагрузки — лишняя работа. Поиск НЕ запоминаем: забытая строка
        // поиска выглядит как «задачи пропали». Ключ с id сотрудника — общий компьютер.
        _listFiltersKey() { return 'buhTasks.listFilters.' + this.currentEmployeeId; },

        _saveListFilters() {
            try {
                localStorage.setItem(this._listFiltersKey(), JSON.stringify({
                    filters: this.filters,
                    dueFilter: this.dueFilter,
                    assignedOnly: this.assignedOnly,
                    showTeam: this.showTeam,
                }));
            } catch (e) { /* приватный режим — просто не запоминаем */ }
        },

        _restoreListFilters() {
            let saved;
            try {
                saved = JSON.parse(localStorage.getItem(this._listFiltersKey()) || 'null');
            } catch (e) { return; }
            if (!saved) return;

            // Тумблер восстанавливаем ПЕРВЫМ: от него зависит, какие строки сейчас в списке,
            // а значит и какие значения воронок считаются живыми в проверке ниже.
            this.showTeam = !!saved.showTeam && this.teamRows.length > 0;

            // Значения могли уйти из списка: задачи закрыли, компанию передали другому.
            // Восстанавливаем только те, что сегодня есть, иначе запомненный отбор
            // встречал бы человека пустым экраном.
            if (saved.filters) {
                this.facets.forEach(f => {
                    const alive = new Set(this.facetSource.flatMap(t => this.facetValues(t, f.key)));
                    this.filters[f.key] = (saved.filters[f.key] || []).filter(v => alive.has(v));
                });
            }
            if (['overdue', 'today'].includes(saved.dueFilter)) {
                this.dueFilter = saved.dueFilter;
            }
            this.assignedOnly = !!saved.assignedOnly;
        },

        // --- Отбор в адресе страницы ---
        // Ссылку со своим срезом («мои просроченные по этой компании») можно сохранить
        // в закладки и переслать. Возврат кнопкой «назад» тоже ничего не теряет.

        _syncListFiltersToUrl() {
            // Чужие параметры адреса не трогаем: на страницу приходят и по ссылкам
            // из уведомлений, со своими метками.
            const params = new URLSearchParams(location.search);
            this.facets.forEach(f => params.delete(f.key));
            ['q', 'due', 'assigned', 'team'].forEach(k => params.delete(k));

            this.facetsToParams(params);
            if (this.listSearch.trim()) params.set('q', this.listSearch.trim());
            if (this.dueFilter !== 'all') params.set('due', this.dueFilter);
            if (this.assignedOnly) params.set('assigned', '1');
            if (this.showTeam) params.set('team', '1');

            const qs = params.toString();
            window.history.replaceState(null, '', qs ? location.pathname + '?' + qs : location.pathname);
        },

        /** Включён ли тумблер «Задачи бухгалтеров» в ссылке или (если отбора в ссылке нет) в памяти. */
        _teamWanted() {
            const params = new URLSearchParams(location.search);
            const hasOwn = this.facets.some(f => params.getAll(f.key).length > 0)
                || ['q', 'due', 'assigned', 'team'].some(k => params.has(k));
            if (hasOwn) return params.get('team') === '1';
            try {
                return !!JSON.parse(localStorage.getItem(this._listFiltersKey()) || 'null')?.showTeam;
            } catch (e) { return false; }
        },

        /** Прочитать отбор из адреса. Возвращает false, если в ссылке его нет. */
        _readListFiltersFromUrl() {
            const params = new URLSearchParams(location.search);
            const hasOwn = this.facets.some(f => params.getAll(f.key).length > 0)
                || ['q', 'due', 'assigned', 'team'].some(k => params.has(k));
            if (!hasOwn) return false;

            // Тумблер читаем до воронок: от него зависит состав списка (см. _restoreListFilters).
            this.showTeam = params.get('team') === '1' && this.teamRows.length > 0;
            this.facetsFromParams(params);
            this.listSearch = params.get('q') || '';
            this.listSearchInput = this.listSearch;
            this.dueFilter = ['overdue', 'today'].includes(params.get('due')) ? params.get('due') : 'all';
            this.assignedOnly = params.get('assigned') === '1';

            return true;
        },

        getElapsed(task) {
            if (task.status === 'running' && task.client_resumed_at != null) {
                return task.elapsed_seconds + Math.max(0, this.now - task.client_resumed_at);
            }
            return task.elapsed_seconds ?? 0;
        },

        // «До вас: Динара 0:30, Айзада 1:05» — кто работал над задачей до передачи.
        handedBeforeLabel(task) {
            const hm = s => Math.floor(s / 3600) + ':' + String(Math.floor(s / 60) % 60).padStart(2, '0');
            return 'До вас: ' + (task.handed_before || []).map(h => h.name + ' ' + hm(h.seconds)).join(', ');
        },

        formatTime(seconds) {
            if (!seconds) return '00:00:00';
            const h = Math.floor(seconds / 3600);
            const m = Math.floor((seconds % 3600) / 60);
            const s = seconds % 60;
            return String(h).padStart(2,'0') + ':' + String(m).padStart(2,'0') + ':' + String(s).padStart(2,'0');
        },

        formatPrice(price) {
            return new Intl.NumberFormat('ru-RU').format(Math.round(price || 0)) + ' сом';
        },

        csrf() {
            return document.querySelector('meta[name="csrf-token"]').content;
        },

        // Чтение данных вкладки. Ошибки разбираем так же, как в post(): наружу null,
        // а человек видит причину, а не пустую вкладку без объяснений.
        async getJson(url) {
            let r;
            try {
                r = await fetch(url, { headers: { 'Accept': 'application/json' } });
            } catch (e) {
                alert('Не удалось связаться с сервером. Проверьте связь и повторите.');
                return null;
            }
            if ((r.redirected && /\/login(\?|$)/.test(r.url)) || r.status === 401 || r.status === 419) {
                alert('Сессия истекла. Обновите страницу и войдите заново.');
                return null;
            }
            const text = await r.text();
            try {
                if (!r.ok) throw new Error('HTTP ' + r.status);
                return JSON.parse(text);
            } catch (e) {
                this.reportBadResponse(url, r.status, text);
                alert('Не удалось загрузить данные. Обновите страницу и повторите.');
                return null;
            }
        },

        // Единственная точка выхода на сервер для действий над задачами.
        // Раньше отсюда возвращался «голый» r.json(): если сервер отвечал не JSON
        // (истекла сессия и нас увели на /login, упал nginx, пропала сеть), разбор
        // падал с исключением прямо посреди обработчика. Вызывающий код не успевал
        // снять task.loading, кнопка навсегда оставалась полупрозрачной и мёртвой —
        // клики по ней гасились проверкой `if (task.loading) return`. Поэтому здесь
        // ловим всё: наружу уходит объект, а пользователь видит причину.
        async post(url, body = null) {
            const headers = { 'X-CSRF-TOKEN': this.csrf(), 'Accept': 'application/json' };
            const options = { method: 'POST', headers };
            if (body !== null) {
                headers['Content-Type'] = 'application/json';
                options.body = JSON.stringify(body);
            }

            let r;
            try {
                r = await fetch(url, options);
            } catch (e) {
                alert('Не удалось связаться с сервером. Проверьте связь и повторите.');
                return { success: false };
            }

            // Устаревшая сессия: запрос увели на страницу входа, данных в ответе нет.
            if (r.redirected && /\/login(\?|$)/.test(r.url)) {
                alert('Сессия истекла. Обновите страницу и войдите заново.');
                return { success: false };
            }

            // Вход слетел (401) или протух CSRF-токен (419): до контроллера запрос не
            // дошёл, и его текст пользователю ничего не скажет. Объясняем сами.
            if (r.status === 401 || r.status === 419) {
                alert('Сессия истекла. Обновите страницу и войдите заново.');
                return { success: false };
            }

            const text = await r.text();
            try {
                return JSON.parse(text);
            } catch (e) {
                this.reportBadResponse(url, r.status, text);
                alert('Сервер вернул неожиданный ответ. Обновите страницу и повторите.');
                return { success: false };
            }
        },

        // Сервер ответил не JSON — в журнал сбоев. Сам пользователь об этом не
        // расскажет («нажал, ничего не произошло»), а без кода ответа и адреса
        // такую поломку потом не найти: в логах приложения её может не быть вовсе,
        // если запрос умер ниже — на php-fpm или прокси.
        reportBadResponse(url, status, body) {
            window.reportClientError?.({
                message: 'Сервер ответил не JSON (код ' + status + ')',
                source:  url,
                status:  status,
                context: (body || '').slice(0, 2000) || '(пустое тело ответа)',
            });
        },

        // Тот же разбор ответа, что в post(), но для запросов с файлом: документ
        // уходит одним запросом с задачей, и JSON-телом тут не обойтись.
        // Наружу всегда уходит объект — на пустой или не-JSON ответ с готовым
        // текстом причины, который вызывающий покажет так, как ему удобно.
        async postForm(url, fd, hint = 'Обновите страницу и проверьте результат.') {
            let r;
            try {
                r = await fetch(url, {
                    method: 'POST',
                    headers: { 'X-CSRF-TOKEN': this.csrf(), 'Accept': 'application/json' },
                    body: fd,
                });
            } catch (e) {
                return { success: false, message: 'Не удалось связаться с сервером. Проверьте связь и повторите.' };
            }

            // Сессия истекла: запрос увели на вход (redirect) либо отбили по 401/419 —
            // до контроллера он не дошёл, и его текст пользователю ничего не скажет.
            if ((r.redirected && /\/login(\?|$)/.test(r.url)) || r.status === 401 || r.status === 419) {
                return { success: false, message: 'Сессия истекла. Обновите страницу и войдите заново.' };
            }

            const text = await r.text();
            try {
                return JSON.parse(text);
            } catch (e) {
                this.reportBadResponse(url, r.status, text);
                // Пустое тело — обычно признак того, что запрос до приложения дошёл,
                // а ответ уже нет: упал php-fpm, 502/504, обрезал прокси. Записать в
                // базу при этом могло успеть, поэтому не «ошибка», а предупреждение:
                // иначе пользователь жмёт кнопку повторно и плодит дубли.
                // Различаем два разных случая. Код 5xx — сервер не смог ответить.
                // Код 2xx с неразобранным телом — сервер ответил нормально, а до нас
                // ответ дошёл повреждённым (оборвался канал, прокси обрезал). Именно
                // так выглядел инцидент 19.08: nginx записал 200 и 855 байт, а браузер
                // получил обрывок и показал «Unexpected end of JSON input».
                const broken = r.ok
                    ? 'Ответ сервера не дошёл целиком (код ' + r.status + '). '
                    : 'Сервер не ответил (код ' + r.status + '). ';

                return { success: false, message: broken + hint };
            }
        },

        // Точечно мутирует поля одной задачи. Важно для производительности:
        // замена элемента массива (this.tasks[idx] = {...}) заставляет x-for пере-сверять
        // все задачи (у сотрудника их сотни) — мутация свойств обновляет только одну строку.
        patch(idx, props) {
            const t = this.tasks[idx];
            for (const k in props) t[k] = props[k];
            this._taskVer++; // статус/поля изменились → кэш чеклиста пересчитается
        },

        // Применяет результат (работает для обоих типов задач)
        applyResult(idx, log) {
            const task = this.tasks[idx];
            const wasCompleted = task.status === 'completed';
            task.loading = false;
            if (task.type === 'planned') task.log_id = log.id;
            task.status = log.status;
            task.elapsed_seconds = log.elapsed_seconds;
            task.review_comment = log.review_comment ?? null;
            if (log.force_closed !== undefined) {
                task.force_closed = !!log.force_closed;
                task.force_close_comment = log.force_close_comment ?? null;
            }
            if (log.documents !== undefined) task.documents = log.documents;
            task.client_resumed_at = log.status === 'running' ? this.now : null;
            this._taskVer++; // статус изменился → кэш чеклиста/списка пересчитается
            window.dispatchEvent(new Event('kubik-clock-changed')); // таймер в шапке перечитает себя

            // Задача только что закрыта → строка пропадает из активного списка (visibleTasks),
            // а её копия добавляется во вкладку «Выполненные» без перезагрузки страницы.
            if (log.status === 'completed' && !wasCompleted) {
                this.addToCompleted(task, log);
            }
        },

        /**
         * Задача, родившаяся «по событию» после закрытия этой.
         *
         * Сервер кладёт готовую строку только когда дочерняя досталась тому, кто
         * сейчас на экране. При приёмке главбухом её получает исполнитель, и тогда
         * spawned приходит пустым — добавлять на чужой экран нечего.
         */
        addSpawned(data) {
            if (!data || !data.spawned) return;
            if (this.tasks.some(t => t.uid === data.spawned.uid)) return; // защита от повтора
            this.tasks.unshift(data.spawned);
            this._taskVer++;
        },

        // Добавляет запись во вкладку «Выполненные» (форма как у контроллера при следующем заходе).
        addToCompleted(task, log) {
            // Вкладку ещё не открывали: закрытая задача придёт с сервера вместе с остальными.
            if (!this.completedLoaded) return;
            const cid = task.type === 'planned' ? 'log_' + log.id : 'adhoc_' + task.adhoc_id;
            if (this.completed.some(c => c.id === cid)) return; // защита от дубля при повторном закрытии
            this.completed.unshift({
                id: cid,
                type: task.type,
                name: task.name,
                branch_label: task.branch_label ?? null,
                client_id: task.client_id ?? null, // нужен фильтру по компании
                client_name: task.client_name ?? '—',
                doer_id: null,   // закрыть задачу может только её исполнитель — значит это своя
                doer_name: null,
                completed_at: new Date().toISOString(),
                employee_comment: task.employee_comment ?? null,
                comment_url: task.type === 'planned'
                    ? '/buhtasks/logs/' + log.id + '/comment'
                    : '/buhtasks/adhoc/' + task.adhoc_id + '/comment',
                elapsed_seconds: task.elapsed_seconds,
                description: task.description ?? null,
                clarification: task.clarification ?? null,
                comment: task.comment ?? null,
                periodicity: task.periodicity ?? null,
                // Отчётный период — как отдаёт контроллер при следующем заходе. У внеплановых
                // в активном списке due_date есть, а в истории его быть не должно: там прочерк.
                reporting_period: task.reporting_period ?? null,
                due_date: task.type === 'planned' ? (task.due_date ?? null) : null,
                allows_quantity: !!task.allows_quantity,
                quantity: task.quantity ?? 0,
                actual_quantity: task.actual_quantity ?? null,
                requires_document: !!task.requires_document,
                documents: task.documents ?? [],
                force_closed: !!task.force_closed,
                force_close_comment: task.force_close_comment ?? null,
                children: (task.children || []).map(c => ({
                    id: c.id,
                    name: c.name,
                    status: c.status,
                    allows_quantity: !!c.allows_quantity,
                    quantity: c.quantity ?? 0,
                    actual_quantity: c.actual_quantity ?? null,
                    requires_document: !!c.requires_document,
                    documents: c.documents ?? [],
                })),
            });
            this.completedPage = 1;
            if (this.taskModalIdx !== null && this.tasks[this.taskModalIdx] === task) {
                this.taskModalIdx = null; // модал закрытой задачи больше не нужен — строки нет
            }
        },

        // Заметка сотрудника в попапе активной задачи — автосохранение по blur.
        // Для плановой задачи сначала лениво создаём лог (как с количеством).
        async saveComment(idx, value) {
            const task = this.tasks[idx];
            const v = (value ?? '').trim();
            if ((task.employee_comment ?? '') === v) return; // без изменений — не дёргаем сервер

            task.employee_comment = v; // оптимистично: сразу подхватят и addToCompleted, и UI

            if (task.type === 'planned') {
                const logId = await this.ensureLog(idx);
                if (!logId) return;
            }
            const data = await this.post(this.actionUrl(task, 'comment'), { employee_comment: v });
            if (data.success) task.employee_comment = data.log.employee_comment;
        },

        // Заметка во вкладке «Выполненные» — редактируется и там (autosave по blur).
        // Эндпоинт задан прямо в записи (comment_url), т.к. записи нет в this.tasks.
        async saveCompletedComment(item, value) {
            const v = (value ?? '').trim();
            if ((item.employee_comment ?? '') === v) return;

            item.employee_comment = v; // оптимистично — строка списка и деталь обновятся сразу
            this._invalidateCompletedSearch(item); // заметка входит в поиск — пересобрать строку
            const data = await this.post(item.comment_url, { employee_comment: v });
            if (data.success) {
                item.employee_comment = data.log.employee_comment;
                this._invalidateCompletedSearch(item);
            }
        },

        /** Сбрасывает закэшированную строку поиска записи и результат фильтрации. */
        _invalidateCompletedSearch(item) {
            item._s = undefined;
            completedCache = { key: null, list: [] };
        },

        // Возвращает URL для действия в зависимости от типа задачи
        actionUrl(task, action) {
            if (task.type === 'adhoc') {
                return `/buhtasks/adhoc/${task.adhoc_id}/${action}`;
            }
            return `/buhtasks/logs/${task.log_id}/${action}`;
        },

        // ===== Проверка главбухом задачи бухгалтера (шаг 7.2) =====
        // Строка review_for_head после «Принять»/«Вернуть» уходит из списка главбуха:
        //  - принять → задача становится completed (у бухгалтера — «выполнено»);
        //  - вернуть → задача становится rework и возвращается бухгалтеру.
        // В обоих случаях у главбуха она больше не «на проверке», поэтому убираем строку.
        async approveReview(idx) {
            const task = this.tasks[idx];
            if (task.loading) return;
            task.loading = true;
            let data;
            try {
                data = await this.post(this.actionUrl(task, 'review-approve'));
            } finally {
                task.loading = false; // что бы ни случилось, кнопка должна ожить
            }
            if (data.success) this.removeReviewRow(task);
            else if (data.message) alert(data.message);
        },
        openReviewReject(idx) {
            this.reviewReject = { show: true, idx, comment: '' };
        },
        async confirmReviewReject() {
            const comment = (this.reviewReject.comment || '').trim();
            if (!comment) return;
            const task = this.tasks[this.reviewReject.idx];
            task.loading = true;
            let data;
            try {
                data = await this.post(this.actionUrl(task, 'review-reject'), { comment });
            } finally {
                task.loading = false;
            }
            this.reviewReject = { show: false, idx: null, comment: '' };
            if (data.success) this.removeReviewRow(task);
            else if (data.message) alert(data.message);
        },
        removeReviewRow(task) {
            if (this.taskModalIdx !== null && this.tasks[this.taskModalIdx] === task) this.taskModalIdx = null;
            this.tasks = this.tasks.filter(t => t !== task);
            this._taskVer++; // состав задач изменился → кэши списка/чеклиста пересчитаются
        },

        // ===== «Документ не нужен»: автор снимает требование документа =====
        async waiveDocument(idx) {
            const task = this.tasks[idx];
            if (!confirm('Снять требование документа? Задачу можно будет завершить без файла.')) return;
            const data = await this.post(`/buhtasks/adhoc/${task.adhoc_id}/waive-document`);
            if (data.success) this.patch(idx, { requires_document: false });
            else if (data.message) alert(data.message);
        },

        async waiveAssignedDocument(t) {
            if (t.loading) return;
            if (!confirm('Снять требование документа? Исполнитель сможет завершить задачу без файла.')) return;
            t.loading = true;
            let data;
            try {
                data = await this.post(`/buhtasks/adhoc/${t.adhoc_id}/waive-document`);
            } finally {
                t.loading = false;
            }
            if (data.success) t.requires_document = false;
            else if (data.message) alert(data.message);
        },

        // ===== Вкладка «Я поручил» =====
        // Поручение с галочкой «с проверкой» приходит на проверку сюда же, поэтому «Принять»
        // и «Вернуть» доступны прямо на вкладке. Та же задача видна и в основном списке
        // (строка review_for_head) — после действия убираем её оттуда, чтобы списки не разошлись.
        async approveAssigned(t) {
            if (t.loading) return;
            t.loading = true;
            let data;
            try {
                data = await this.post(`/buhtasks/adhoc/${t.adhoc_id}/review-approve`);
            } finally {
                t.loading = false; // иначе кнопка залипает в disabled и клики перестают проходить
            }
            if (!data.success) {
                if (data.message) alert(data.message);
                return;
            }

            t.status = 'completed';
            t.is_overdue = false;
            this.dropAssignedFromList(t.adhoc_id);
            this.recalcAssignedAlert();
        },
        openAssignedReject(t) {
            this.assignedReject = { show: true, task: t, comment: '' };
        },
        async confirmAssignedReject() {
            const comment = (this.assignedReject.comment || '').trim();
            if (!comment) return;
            const t = this.assignedReject.task;
            t.loading = true;
            let data;
            try {
                data = await this.post(`/buhtasks/adhoc/${t.adhoc_id}/review-reject`, { comment });
            } finally {
                t.loading = false;
            }
            this.assignedReject = { show: false, task: null, comment: '' };
            if (!data.success) {
                if (data.message) alert(data.message);
                return;
            }

            t.status = 'rework';
            t.review_comment = comment;
            this.dropAssignedFromList(t.adhoc_id);
            this.recalcAssignedAlert();
        },

        /** Убирает строку задачи из основного списка (она попадала туда как «на проверке»). */
        dropAssignedFromList(adhocId) {
            const uid = 'review_adhoc_' + adhocId;
            if (!this.tasks.some(x => x.uid === uid)) return;
            const row = this.tasks.find(x => x.uid === uid);
            if (this.taskModalIdx !== null && this.tasks[this.taskModalIdx] === row) this.taskModalIdx = null;
            this.tasks = this.tasks.filter(x => x.uid !== uid);
            this._taskVer++;
        },

        /** Цифра на вкладке: просроченные и ещё не начатые. */
        recalcAssignedAlert() {
            this.assignedAlertCount = this.assignedTasks
                .filter(t => t.is_overdue || t.status === 'pending').length;
        },

        // Удаление произвольной (внеплановой) задачи. Доступно только для is_custom —
        // кнопка в модалке показывается лишь у таких задач.
        async deleteTask() {
            const idx = this.deleteConfirm.idx;
            if (idx === null) return;
            const task = this.tasks[idx];
            this.deleteConfirm = { show: false, idx: null };
            if (task.loading) return;
            task.loading = true;
            const data = await this.post(this.actionUrl(task, 'delete'));
            task.loading = false;
            if (data.success) {
                if (this.taskModalIdx !== null && this.tasks[this.taskModalIdx] === task) this.taskModalIdx = null;
                this.tasks = this.tasks.filter(t => t !== task);
                this._taskVer++; // состав задач изменился → кэши списка/чеклиста пересчитаются
            }
        },

        async ensureLog(idx) {
            const task = this.tasks[idx];
            if (task.log_id) return task.log_id;

            const data = await this.post('/buhtasks/logs', {
                client_id:        task.client_id,
                estimate_item_id: task.item_id,
                year:             task.year,
                month:            task.month,
                due_date:         task.slot, // weekly → дата вхождения, иначе null
            });
            if (data.success) {
                this.tasks[idx].log_id = data.log.id;
                return data.log.id;
            }
            return null;
        },

        askStart(idx) {
            this.startConfirm = { show: true, idx };
        },

        confirmStart() {
            const idx = this.startConfirm.idx;
            this.startConfirm = { show: false, idx: null };
            if (idx !== null) this.startTask(idx);
        },

        async startTask(idx) {
            const task = this.tasks[idx];
            this.patch(idx, { loading: true });

            if (task.type === 'planned') {
                const logId = await this.ensureLog(idx);
                if (!logId) { this.patch(idx, { loading: false }); return; }
            }

            const data = await this.post(this.actionUrl(this.tasks[idx], 'start'));
            if (data.success) { this.applyResult(idx, data.log); this.applyPausedClocks(data.paused); }
            else this.patch(idx, { loading: false });
        },

        async resumeTask(idx) {
            this.patch(idx, { loading: true });
            const data = await this.post(this.actionUrl(this.tasks[idx], 'start'));
            if (data.success) { this.applyResult(idx, data.log); this.applyPausedClocks(data.paused); }
            else this.patch(idx, { loading: false });
        },

        // Сервер ставит на паузу всё, что шло у сотрудника до этого старта. Показываем паузу
        // на своих строках; задачи не с этого экрана (другой месяц) просто пропускаем.
        applyPausedClocks(paused) {
            if (!paused || paused.length === 0) return;

            const names = this.applyClockLogs(paused);

            this.clockNotice = names.length === 1
                ? `Задача «${names[0]}» поставлена на паузу`
                : names.length > 1
                    ? `На паузу поставлены: ${names.map(n => `«${n}»`).join(', ')}`
                    : 'Задача, которая шла до этого, поставлена на паузу';
            clearTimeout(this._clockNoticeTimer);
            this._clockNoticeTimer = setTimeout(() => { this.clockNotice = ''; }, 5000);
        },

        // Ответы сервера по задачам, которые изменились не от кнопки на их строке
        // (пауза при старте другой, пауза из шапки). Возвращает названия найденных.
        applyClockLogs(items) {
            const names = [];
            for (const p of items) {
                const idx = this.tasks.findIndex(t => t.type === p.type
                    && (p.type === 'adhoc' ? t.adhoc_id === p.log.id : t.log_id === p.log.id));
                if (idx === -1) continue;
                this.applyResult(idx, p.log);
                names.push(this.tasks[idx].name);
            }
            return names;
        },

        async pauseTask(idx) {
            this.patch(idx, { loading: true });
            const data = await this.post(this.actionUrl(this.tasks[idx], 'pause'));
            if (data.success) this.applyResult(idx, data.log);
            else this.patch(idx, { loading: false });
        },

        // ===== Подпункты прямо в списке: счётчик «2/5» и раскрытие под названием =====
        childrenDoneCount(task) {
            return (task.children || []).filter(c => c.status === 'completed').length;
        },

        childrenRowOpen(task) {
            return !!this.openChildrenRows[task.uid];
        },

        toggleChildrenRow(task) {
            this.openChildrenRows = { ...this.openChildrenRows, [task.uid]: !this.openChildrenRows[task.uid] };
        },

        // Галочку в списке не трогаем, если задача не своя (на проверке у главбуха, задача
        // бухгалтера) или подпункт уже ушёл на проверку: те же запреты, что в карточке.
        childLocked(task, child) {
            return !!(task.is_team || task.review_for_head) || child.status === 'review';
        },

        // Все подпункты (чекбоксы) отмечены? Без подпунктов — считается выполнимой.
        allChildrenDone(task) {
            if (!task.children || task.children.length === 0) return true;
            return task.children.every(c => c.status === 'completed');
        },

        async completeTask(idx) {
            // Задачу с подпунктами нельзя закрыть, пока не отмечены все чекбоксы
            if (!this.allChildrenDone(this.tasks[idx])) {
                this.checklistRequiredModal = { show: true, taskIdx: idx };
                return;
            }

            this.patch(idx, { loading: true });

            if (this.tasks[idx].type === 'planned') {
                const logId = await this.ensureLog(idx);
                if (!logId) { this.patch(idx, { loading: false }); return; }
            }

            const data = await this.post(this.actionUrl(this.tasks[idx], 'complete'));
            if (data.success) {
                this.applyResult(idx, data.log);
                this.addSpawned(data);
            } else {
                this.patch(idx, { loading: false });
                if (data.requires_document) this.docRequiredModal = { show: true, taskIdx: idx };
                if (data.requires_checklist) this.checklistRequiredModal = { show: true, taskIdx: idx };
            }
        },

        // ===== Принудительное закрытие: в обход документа и подпунктов, причина обязательна =====
        openForceClose(idx) {
            this.forceCloseModal = { show: true, taskIdx: idx, reason: '', comment: '', error: '', saving: false };
        },

        closeForceClose() {
            this.forceCloseModal = { show: false, taskIdx: null, reason: '', comment: '', error: '', saving: false };
        },

        async submitForceClose() {
            const idx = this.forceCloseModal.taskIdx;
            if (idx === null || this.forceCloseModal.saving) return;

            const reason  = this.forceCloseModal.reason;
            const comment = (this.forceCloseModal.comment ?? '').trim();
            if (!reason) {
                this.forceCloseModal.error = 'Выберите, почему задача закрывается без документа';
                return;
            }
            if (reason === 'other' && !comment) {
                this.forceCloseModal.error = 'Для «Другое» напишите причину';
                return;
            }

            this.forceCloseModal.saving = true;
            this.forceCloseModal.error = '';
            this.patch(idx, { loading: true });

            const logId = await this.ensureLog(idx);
            if (!logId) {
                this.patch(idx, { loading: false });
                this.forceCloseModal.saving = false;
                this.forceCloseModal.error = 'Не удалось закрыть задачу, попробуйте ещё раз';
                return;
            }

            const data = await this.post(this.actionUrl(this.tasks[idx], 'force-complete'), { reason, comment });
            if (data.success) {
                this.closeForceClose();
                this.applyResult(idx, data.log);
                this.addSpawned(data);
            } else {
                this.patch(idx, { loading: false });
                this.forceCloseModal.saving = false;
                this.forceCloseModal.error = data.message || 'Не удалось закрыть задачу, попробуйте ещё раз';
            }
        },

        async resetTask(idx) {
            this.patch(idx, { loading: true });
            const data = await this.post(this.actionUrl(this.tasks[idx], 'reset'));
            if (data.success) this.applyResult(idx, data.log);
            else this.patch(idx, { loading: false });
        },

        // Открытие модалки, а не голое showCreateModal = true.
        //
        // createError раньше не сбрасывался нигде, кроме самой отправки: сообщение
        // о неудаче оставалось в плашке и всплывало при следующем открытии формы —
        // спустя часы, уже неактуальное. Именно так разбор инцидента 19.08 увёл нас
        // на несколько часов в сторону: на скриншоте была ошибка, случившаяся утром,
        // а искали мы поломку во времени скриншота.
        openCreateModal() {
            this.createError = '';
            this.resetPickers();
            this.showCreateModal = true;
        },

        /** Открытые списки и набранный поиск в форме новой задачи не должны переживать её. */
        resetPickers() {
            this.picker = {
                employee: { open: false, q: '', hi: 0 },
                catalog:  { open: false, q: '', hi: 0 },
            };
        },

        resetNewTask() {
            this.newTask = {
                source: 'custom', service_id: '',
                name: '', description: '', clarification: '', requires_review: false, requires_document: false, due_date: '',
                employee_ids: [this.currentEmployeeId], chosenClients: {},
                mode: 'employees', companyPicks: {},
            };
            this.companySearch     = '';
            this.companyOnlyChosen = false;
            this.bulkPerformer     = '';
            this.assigneeOpen   = {};
            this.assigneeSearch = {};
            this.dueDateTouched = false;
            pendingFiles.delete('create');
            this.newTaskFileName = null;
            this.resetPickers();
        },

        // --- Поля с поиском в форме новой задачи (сотрудник и услуга) ---

        /**
         * Отфильтрованный список: {rows, total}. Рисуем не больше PICKER_LIMIT строк —
         * иначе на каждый набранный символ браузер перерисовывал бы сотни узлов.
         * total нужен, чтобы честно сказать, что показано не всё.
         */
        filterOptions(list, q) {
            const needle = (q || '').trim().toLowerCase();
            const found  = needle
                ? (list || []).filter(o => (o.name || '').toLowerCase().includes(needle))
                : (list || []);

            return { rows: found.slice(0, PICKER_LIMIT), total: found.length };
        },

        // Имена намеренно длинные: списки в попапе «Добавить задачу» — не то же самое,
        // что значения воронки «Компания», и одноимённый геттер молча перетёр бы соседа.
        // Уже выбранных в «Кому» в списке не показываем: второй раз добавлять некого.
        get assigneePickerOptions() {
            const chosen = new Set(this.newTask.employee_ids.map(String));
            const rows   = this.employees
                .filter(e => !chosen.has(String(e.id)))
                .map(e => ({ id: e.id, name: e.full_name }));

            return this.filterOptions(rows, this.picker.employee.q);
        },
        get catalogPickerOptions() { return this.filterOptions(this.catalog, this.picker.catalog.q); },

        get selectedServiceName() {
            return this.pickedService ? this.pickedService.name : '';
        },

        // Открываем с пустым запросом: выбранное видно в подсказке поля, а печатать
        // человек начинает с чистого листа, не стирая предыдущее название.
        openPicker(kind) {
            this.picker[kind].open = true;
            this.picker[kind].q    = '';
            this.picker[kind].hi   = 0;
        },

        closePicker(kind) { this.picker[kind].open = false; },

        pickerRows(kind) {
            return kind === 'employee' ? this.assigneePickerOptions.rows : this.catalogPickerOptions.rows;
        },

        movePicker(kind, delta) {
            const rows = this.pickerRows(kind);
            if (!rows.length) return;
            this.picker[kind].open = true;
            this.picker[kind].hi   = (this.picker[kind].hi + delta + rows.length) % rows.length;
        },

        chooseHighlighted(kind) {
            const row = this.pickerRows(kind)[this.picker[kind].hi];
            if (!row) return;
            kind === 'employee' ? this.pickAssignee(row) : this.pickService(row);
        },

        // Поле не закрываем: следующего сотрудника можно набрать сразу.
        pickAssignee(row) {
            this.newTask.employee_ids.push(row.id);
            this.picker.employee = { open: true, q: '', hi: 0 };
        },

        removeAssignee(id) {
            this.newTask.employee_ids = this.newTask.employee_ids.filter(x => String(x) !== String(id));
            const { [id]: _, ...rest } = this.newTask.chosenClients;
            this.newTask.chosenClients = rest;
        },

        employeeName(id) {
            const e = this.employees.find(x => String(x.id) === String(id));
            return e ? e.full_name : 'Сотрудник #' + id;
        },

        // Компании сотрудника в том же порядке, что и общий список (по названию).
        clientsOfAssignee(id) {
            const own = new Set((this.employeeClients[id] || []).map(String));
            return (this.allClients || []).filter(c => own.has(String(c.id)));
        },

        filteredClientsOfAssignee(id) {
            const needle = (this.assigneeSearch[id] || '').trim().toLowerCase();
            const list   = this.clientsOfAssignee(id);
            return needle ? list.filter(c => (c.name || '').toLowerCase().includes(needle)) : list;
        },

        isClientChosen(id, clientId) {
            return (this.newTask.chosenClients[id] || []).some(x => String(x) === String(clientId));
        },

        toggleClientChosen(id, clientId) {
            const list = this.newTask.chosenClients[id] || [];
            const next = this.isClientChosen(id, clientId)
                ? list.filter(x => String(x) !== String(clientId))
                : [...list, clientId];
            this.newTask.chosenClients = { ...this.newTask.chosenClients, [id]: next };
        },

        // «Все» отмечает найденные поиском, если он набран, иначе все компании сотрудника.
        setAssigneeClients(id, all) {
            const ids = all ? this.filteredClientsOfAssignee(id).map(c => c.id) : [];
            const merged = all ? [...new Set([...(this.newTask.chosenClients[id] || []), ...ids])] : [];
            this.newTask.chosenClients = { ...this.newTask.chosenClients, [id]: merged };
        },

        assigneeClientsLabel(id) {
            const total = this.clientsOfAssignee(id).length;
            if (!total) return 'без компании';
            const chosen = (this.newTask.chosenClients[id] || []).length;
            return chosen ? 'выбрано ' + chosen + ' из ' + total : 'без компании, всего ' + total;
        },

        isAssigneeOpen(id) { return this.assigneeOpen[id] !== false; },

        toggleAssigneeOpen(id) {
            this.assigneeOpen = { ...this.assigneeOpen, [id]: !this.isAssigneeOpen(id) };
        },

        setAssigneeSearch(id, q) {
            this.assigneeSearch = { ...this.assigneeSearch, [id]: q };
        },

        /**
         * Что уйдёт на сервер: [{employee_id, client_ids}] — по открытому режиму.
         * «По компаниям» сводится к тому же виду: отмеченные компании собраны по исполнителю.
         */
        get batchAssignments() {
            if (this.newTask.mode === 'companies') {
                const byEmployee = {};
                for (const [clientId, employeeId] of Object.entries(this.newTask.companyPicks)) {
                    (byEmployee[employeeId] = byEmployee[employeeId] || []).push(Number(clientId));
                }
                return Object.entries(byEmployee).map(([id, clientIds]) => ({ employee_id: Number(id), client_ids: clientIds }));
            }

            return this.newTask.employee_ids.map(id => ({ employee_id: id, client_ids: this.newTask.chosenClients[id] || [] }));
        },

        get assigneesIncludeMe() {
            return this.batchAssignments.some(a => String(a.employee_id) === String(this.currentEmployeeId));
        },

        get assigneesIncludeOthers() {
            return this.batchAssignments.some(a => String(a.employee_id) !== String(this.currentEmployeeId));
        },

        get batchTaskCount() {
            // По одной на компанию, у сотрудника без компаний — одна.
            return this.batchAssignments.reduce((sum, a) => sum + Math.max(1, a.client_ids.length), 0);
        },

        get batchSummary() {
            const n = this.batchTaskCount;
            if (n > this.maxBatchTasks) {
                return 'Не больше ' + this.maxBatchTasks + ' задач за раз, сейчас выбрано ' + n;
            }
            const parts = this.batchAssignments.map(a => a.client_ids.length
                ? this.employeeName(a.employee_id) + ': ' + a.client_ids.length
                : this.employeeName(a.employee_id) + ': 1 без компании');

            return 'Будет создано ' + n + ' ' + this.taskWord(n, 'задача') + '. ' + parts.join(', ');
        },

        // --- Общая компания у двоих в режиме «По сотрудникам» ---

        /** Компании, отмеченные больше чем у одного сотрудника: по ним будет по две задачи. */
        get sharedChosenClients() {
            const seen = {};
            this.newTask.employee_ids.forEach(id => (this.newTask.chosenClients[id] || [])
                .forEach(c => { seen[c] = (seen[c] || 0) + 1; }));

            return (this.allClients || []).filter(c => (seen[c.id] || 0) > 1);
        },

        get sharedChosenText() {
            const list  = this.sharedChosenClients;
            const names = list.slice(0, 3).map(c => c.name).join(', ') + (list.length > 3 ? ' и ещё ' + (list.length - 3) : '');

            return (list.length === 1 ? names + ' отмечена у нескольких сотрудников, по ней будет несколько задач'
                : names + ' отмечены у нескольких сотрудников, по ним будет по несколько задач');
        },

        /** Оставить каждую общую компанию только у первого из выбранных сотрудников. */
        keepSharedAtFirst() {
            const taken = new Set();
            const next  = {};
            this.newTask.employee_ids.forEach(id => {
                next[id] = (this.newTask.chosenClients[id] || []).filter(c => {
                    if (taken.has(String(c))) return false;
                    taken.add(String(c));
                    return true;
                });
            });
            this.newTask.chosenClients = next;
        },

        // --- Режим «По компаниям» ---

        /** Кому можно поручить компанию: связанные с ней работающие сотрудники, ответственный первым. */
        performersOf(clientId) {
            return clientPerformers[clientId] || [];
        },

        performerLabel(client, employeeId) {
            return this.employeeName(employeeId)
                + (String(client.responsible_employee_id) === String(employeeId) ? ' (ответственный)' : '');
        },

        /** Исполнитель по умолчанию: ответственный, а если он не работает — первый связанный. */
        defaultPerformer(clientId) {
            return this.performersOf(clientId)[0] ?? null;
        },

        isCompanyPicked(clientId) {
            return this.newTask.companyPicks[clientId] !== undefined;
        },

        toggleCompany(client) {
            if (this.isCompanyPicked(client.id)) {
                const { [client.id]: _, ...rest } = this.newTask.companyPicks;
                this.newTask.companyPicks = rest;
                return;
            }
            const performer = this.bulkPerformerFor(client.id);
            if (performer === null) return;
            this.newTask.companyPicks = { ...this.newTask.companyPicks, [client.id]: performer };
        },

        setCompanyPerformer(clientId, employeeId) {
            this.newTask.companyPicks = { ...this.newTask.companyPicks, [clientId]: Number(employeeId) };
        },

        /** Исполнитель для новой отметки: выбранный в «Поручить всем», если он связан с компанией. */
        bulkPerformerFor(clientId) {
            const chosen = this.bulkPerformer;
            if (chosen && this.performersOf(clientId).some(e => String(e) === String(chosen))) return Number(chosen);
            return this.defaultPerformer(clientId);
        },

        get pickedCompanyCount() {
            return Object.keys(this.newTask.companyPicks).length;
        },

        // Кого предложить в «Поручить всем»: тех, кто связан хоть с одной отмеченной компанией.
        get bulkPerformerOptions() {
            const ids = new Set();
            Object.keys(this.newTask.companyPicks).forEach(c => this.performersOf(c).forEach(e => ids.add(e)));

            return this.employees.filter(e => ids.has(e.id)).map(e => e.id);
        },

        // Сотрудник — там, где он связан с компанией; у остальных — ответственный.
        applyBulkPerformer() {
            const next = {};
            Object.keys(this.newTask.companyPicks).forEach(c => { next[c] = this.bulkPerformerFor(c); });
            this.newTask.companyPicks = next;
        },

        get companyRows() {
            const needle = this.companySearch.trim().toLowerCase();
            const found  = (this.allClients || []).filter(c =>
                (!needle || (c.name || '').toLowerCase().includes(needle))
                && (!this.companyOnlyChosen || this.isCompanyPicked(c.id)));

            return { rows: found.slice(0, COMPANY_ROWS_LIMIT), total: found.length };
        },

        // «Все» — найденные поиском, кому есть кому поручить; уже отмеченные не трогаем.
        pickAllCompanies() {
            const next = { ...this.newTask.companyPicks };
            this.companyRows.rows.forEach(c => {
                if (next[c.id] === undefined && this.performersOf(c.id).length) next[c.id] = this.bulkPerformerFor(c.id);
            });
            this.newTask.companyPicks = next;
        },

        clearCompanies() {
            this.newTask.companyPicks = {};
        },

        get createButtonLabel() {
            const n = this.batchTaskCount;
            return n > 1 ? 'Создать ' + n + ' ' + this.taskWord(n) : 'Создать задачу';
        },

        taskWord(n, one = 'задачу') {
            const m10 = n % 10, m100 = n % 100;
            if (m10 === 1 && m100 !== 11) return one;
            if (m10 >= 2 && m10 <= 4 && (m100 < 12 || m100 > 14)) return 'задачи';
            return 'задач';
        },

        pickService(service) {
            this.newTask.service_id = service.id;
            this.onCatalogPick();
            this.closePicker('catalog');
        },

        clearPick(kind) {
            this.newTask.service_id = '';
            this.picker[kind] = { open: false, q: '', hi: 0 };
        },

        // При выборе услуги из каталога подставляем её название (берём только имя).
        // У БП «по запросу» дат в каталоге нет, зато есть срок в днях: считаем дату
        // как сегодня плюс эти календарные дни. Если дату уже правили руками, не трогаем.
        onCatalogPick() {
            const svc = this.catalog.find(s => String(s.id) === String(this.newTask.service_id));
            if (!svc) return;
            this.newTask.name = svc.name;
            // Правило БП переносим как значение по умолчанию: автор вправе переключить.
            this.newTask.requires_document = !!svc.requires_document;
            if (svc.on_request && svc.deadline_days && !this.dueDateTouched) {
                this.newTask.due_date = this.dateFromToday(svc.deadline_days);
            }
        },

        /** Дата через N календарных дней от сегодня, в формате поля type=date. */
        dateFromToday(days) {
            const d = new Date();
            d.setDate(d.getDate() + parseInt(days));
            return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0');
        },

        /** Срок в днях у выбранного БП «по запросу» (иначе null) — для подсказки под датой. */
        get onRequestDays() {
            const svc = this.pickedService;
            return (this.newTask.source === 'catalog' && svc && svc.on_request && svc.deadline_days)
                ? svc.deadline_days
                : null;
        },

        // Услуга, выбранная в форме: из неё показываем описание и подпункты — то же,
        // что уедет в задачу снимком при сохранении.
        get pickedService() {
            if (!this.newTask.service_id) return null;
            return this.catalog.find(s => String(s.id) === String(this.newTask.service_id)) || null;
        },

        // Необязательный документ к новой задаче (File держим вне реактивного state).
        selectCreateDocument(event) {
            const file = event.target.files[0];
            if (!file) return;
            pendingFiles.set('create', file);
            this.newTaskFileName = file.name;
            event.target.value = '';
        },

        async createTask() {
            this.createError = '';

            // Внеплановая задача сотруднику — в смету не пишем. Источник: своя или из каталога.
            if (!this.newTask.name.trim())  { this.createError = 'Введите название задачи'; return; }
            if (!this.batchAssignments.length) {
                this.createError = this.newTask.mode === 'companies' ? 'Отметьте компании' : 'Выберите сотрудника';
                return;
            }
            if (this.batchTaskCount > this.maxBatchTasks) { this.createError = this.batchSummary; return; }
            if (!this.newTask.due_date)     { this.createError = 'Укажите дату'; return; }

            this.creating = true;

            try {
                // FormData — чтобы приложить необязательный документ в одном запросе.
                const fd = new FormData();
                this.batchAssignments.forEach((a, i) => {
                    fd.append('assignments[' + i + '][employee_id]', a.employee_id);
                    a.client_ids.forEach(c => fd.append('assignments[' + i + '][client_ids][]', c));
                });
                if (this.newTask.source === 'catalog' && this.newTask.service_id) {
                    fd.append('service_id', this.newTask.service_id);
                }
                fd.append('name', this.newTask.name.trim());
                if (this.newTask.description.trim()) fd.append('description', this.newTask.description.trim());
                if (this.newTask.clarification.trim()) fd.append('clarification', this.newTask.clarification.trim());
                fd.append('requires_review', this.newTask.requires_review ? '1' : '0');
                fd.append('requires_document', this.newTask.requires_document ? '1' : '0');
                fd.append('due_date', this.newTask.due_date);
                const file = pendingFiles.get('create');
                if (file) fd.append('file', file);

                const data = await this.postForm(
                    '/buhtasks/adhoc/batch', fd,
                    'Обновите страницу и проверьте список — задачи могли создаться.',
                );

                if (data.success) {
                    pendingFiles.delete('create');
                    // В текущий список — только свои задачи (остальные у назначенных сотрудников).
                    // unshift (в начало), чтобы созданная задача сразу попадала в видимое окно пагинации.
                    (data.tasks || []).forEach(t => this.tasks.unshift(t));
                    // Поручения другим — сразу во вкладку «Я поручил», чтобы они не пропали из виду
                    if ((data.assigned || []).length) {
                        data.assigned.forEach(a => this.assignedTasks.unshift(a));
                        this.recalcAssignedAlert();
                    }
                    this.resetNewTask();
                    this.showCreateModal = false;
                } else {
                    this.createError = data.message || 'Ошибка создания задачи';
                }
            } catch (e) {
                this.createError = 'Ошибка: ' + e.message;
            }

            this.creating = false;
        },
    });
}

// «Сроки по клиентам» — уведомление (только чтение): срез просроченных/сегодняшних задач.
// Источник тот же, что и у таблицы; завершать отсюда нельзя — задачу закрывают в таблице.
function taskReminders(initial, serverCounts) {
    return {
        items: initial || [],
        // Истинные счётчики с сервера (items обрезаны до первых N для лёгкости рендера)
        counts: serverCounts || { overdue: 0, today: 0 },
        open: false,

        init() {
            // Интуитивно: если есть срочное (просрочено/сегодня) — раскрываем,
            // иначе сворачиваем, чтобы таблица была сразу на виду.
            // Ручной выбор пользователя запоминаем и уважаем при следующих заходах.
            const saved = localStorage.getItem('buhReminders.open');
            this.open = saved === null
                ? (this.counts.overdue > 0 || this.counts.today > 0)
                : saved === '1';
        },
        toggle() {
            this.open = !this.open;
            localStorage.setItem('buhReminders.open', this.open ? '1' : '0');
        },

        today() { const d = new Date(); d.setHours(0, 0, 0, 0); return d; },
        daysUntil(r) {
            const due = new Date(r.due_date + 'T00:00:00');
            return Math.round((due - this.today()) / 86400000);
        },

        get groups() {
            const make = (key, label, filter, cls) => ({ key, label, items: this.items.filter(filter), ...cls });
            return [
                make('overdue', 'Просрочено', r => this.daysUntil(r) < 0,
                    { headClass: 'text-red-600 bg-red-50', rowClass: 'bg-red-50/30', dateClass: 'text-red-600' }),
                make('today', 'Сегодня', r => this.daysUntil(r) === 0,
                    { headClass: 'text-orange-600 bg-orange-50', rowClass: 'bg-orange-50/20', dateClass: 'text-orange-600' }),
            ];
        },

        fmtDate(s) {
            const [, m, d] = s.split('-');
            const months = ['янв','фев','мар','апр','мая','июн','июл','авг','сен','окт','ноя','дек'];
            return parseInt(d) + ' ' + months[parseInt(m) - 1];
        },
        relLabel(r) {
            const d = this.daysUntil(r);
            if (d < 0) return 'просрочено на ' + Math.abs(d) + ' ' + this.plural(Math.abs(d), 'день', 'дня', 'дней');
            if (d === 0) return 'сегодня';
            if (d === 1) return 'завтра';
            return 'через ' + d + ' ' + this.plural(d, 'день', 'дня', 'дней');
        },
        plural(n, one, few, many) {
            const m10 = n % 10, m100 = n % 100;
            if (m10 === 1 && m100 !== 11) return one;
            if (m10 >= 2 && m10 <= 4 && (m100 < 10 || m100 >= 20)) return few;
            return many;
        },
    };
}
</script>
@endsection
