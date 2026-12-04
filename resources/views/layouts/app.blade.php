<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>@yield('title', 'Kubik')</title>
    <link rel="icon" type="image/svg+xml" href="{{ asset('images/kubik-icon.svg') }}">
    {{-- Скомпилированный Tailwind (Vite). НЕ возвращать Play CDN (cdn.tailwindcss.com):
         он компилит CSS в браузере и пересканирует DOM на каждый рендер Alpine — это давало ~7с LCP. --}}
    @vite('resources/css/app.css')
    @stack('styles')
    <style>
        /* Smooth scrollbar */
        ::-webkit-scrollbar {
            width: 6px;
            height: 6px;
        }
        ::-webkit-scrollbar-track {
            background: transparent;
        }
        ::-webkit-scrollbar-thumb {
            background: #cbd5e1;
            border-radius: 3px;
        }
        ::-webkit-scrollbar-thumb:hover {
            background: #94a3b8;
        }

        /* Dropdown animation */
        .dropdown-enter {
            opacity: 0;
            transform: translateY(-8px) scale(0.96);
        }
        .dropdown-enter-active {
            opacity: 1;
            transform: translateY(0) scale(1);
            transition: all 0.2s cubic-bezier(0.4, 0, 0.2, 1);
        }
        .dropdown-leave-active {
            opacity: 0;
            transform: translateY(-8px) scale(0.96);
            transition: all 0.15s cubic-bezier(0.4, 0, 0.2, 1);
        }

        /* Alert animations */
        @keyframes slideIn {
            from {
                opacity: 0;
                transform: translateY(-10px);
            }
            to {
                opacity: 1;
                transform: translateY(0);
            }
        }
        .alert-animate {
            animation: slideIn 0.3s ease-out;
        }

        /* Загрузка Kubik, компонент x-kubik-loader. Сдвиг 122.22% = шаг клетки (45% + 10%
           зазора) в долях самой клетки, поэтому работает при любом --kl-size. */
        .kubik-loader { position: relative; display: inline-block; flex: none; width: var(--kl-size, 40px); height: var(--kl-size, 40px); }
        .kubik-loader > span { position: absolute; width: 45%; height: 45%; border-radius: 22%; background: #EDE5FF; }
        .kubik-loader > span:nth-child(1) { left: 0; top: 0; }
        .kubik-loader > span:nth-child(2) { right: 0; top: 0; }
        .kubik-loader > span:nth-child(3) { left: 0; bottom: 0; }
        .kubik-loader > span:nth-child(4) { right: 0; bottom: 0; }
        .kubik-loader > .kubik-loader-dot { left: 0; top: 0; background: #7C3AED; animation: kubik-loader-move 1s cubic-bezier(.6, 0, .3, 1) infinite; }
        @keyframes kubik-loader-move {
            0%, 6%    { transform: translate(0, 0); }
            25%, 31%  { transform: translate(122.22%, 0); }
            50%, 56%  { transform: translate(122.22%, 122.22%); }
            75%, 81%  { transform: translate(0, 122.22%); }
            100%      { transform: translate(0, 0); }
        }
        /* На цветной кнопке: белый кубик по полупрозрачным клеткам */
        .kubik-loader-white > span { background: rgba(255, 255, 255, .35); }
        .kubik-loader-white > .kubik-loader-dot { background: #fff; }
        @media (prefers-reduced-motion: reduce) { .kubik-loader > .kubik-loader-dot { animation-duration: 3s; } }

        /* Экран загрузки между страницами. Клики не ловит: если навигация не случится
           (скачивание файла), он не запрёт страницу, а сам уйдёт по таймеру. */
        #kubik-page-loader { position: fixed; inset: 0; z-index: 9999; display: none; align-items: center; justify-content: center; background: rgba(248, 250, 252, .6); pointer-events: none; }
        #kubik-page-loader.is-on { display: flex; animation: slideIn .15s ease-out; }
        #kubik-page-loader > div { padding: 22px; border-radius: 18px; background: #fff; box-shadow: 0 10px 30px rgba(76, 29, 149, .15); }
    </style>
</head>
@php
    // Владелец системы, зашедший внутрь чужой фирмы. Полоса висит всё время,
    // чтобы он не забыл, где находится, и не начал править чужие данные,
    // думая, что он у себя.
    $vendorInsideTenant = \App\Support\Impersonation::tenantName();
    $vendorActingAs = \App\Support\Impersonation::actingAs();
@endphp
<body class="bg-slate-50 min-h-screen antialiased {{ $vendorInsideTenant ? 'pb-14' : '' }}">
{{-- Сбор ошибок страницы. Стоит первым скриптом намеренно: то, что сломается
     ниже, должно попасть в журнал, а не остаться в консоли у одного человека.

     Поводом стала ошибка «Unexpected end of JSON input» при создании задачи:
     о ней мы узнали от клиента, потому что браузерные сбои не собирались вовсе.
     Теперь они уходят на /client-errors и видны владельцу системы сразу. --}}
<script>
(function () {
    const ENDPOINT = @js(route('client-errors.store'));

    // Ограничители — от лавины. Зациклившийся рендер способен звать обработчик
    // ошибок десятки раз в секунду; в журнал от этого полезнее не станет, а вот
    // положить страницу и сервер запросами — вполне.
    const MAX_PER_PAGE = 5;
    const seen = new Set();
    let sent = 0;
    let sending = false;

    function report(payload) {
        // Ошибка внутри самой отправки не должна порождать новую отправку.
        if (sending || sent >= MAX_PER_PAGE) return;

        const key = (payload.message || '') + '|' + (payload.source || '');
        if (seen.has(key)) return;
        seen.add(key);
        sent++;

        sending = true;
        try {
            fetch(ENDPOINT, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || '',
                },
                body: JSON.stringify({
                    message: String(payload.message || 'Неизвестная ошибка').slice(0, 1000),
                    source:  payload.source ? String(payload.source).slice(0, 500) : null,
                    url:     location.href.slice(0, 500),
                    status:  payload.status ?? null,
                    context: payload.context ? String(payload.context).slice(0, 5000) : null,
                }),
                // Страницу могут закрыть сразу после сбоя — запрос должен успеть уйти.
                keepalive: true,
            }).catch(() => {}).finally(() => { sending = false; });
        } catch (e) {
            sending = false;
        }
    }

    // Доступно страницам: там, где сбой понятен коду (сервер ответил не тем),
    // сообщение осмысленнее, чем всё, что можно достать из перехватчиков ниже.
    window.reportClientError = report;

    window.addEventListener('error', function (e) {
        report({
            message: e.message,
            source:  e.filename ? e.filename + ':' + e.lineno + ':' + e.colno : null,
            context: e.error?.stack || null,
        });
    });

    // Необработанный отказ промиса: именно так выглядит упавший await fetch.
    window.addEventListener('unhandledrejection', function (e) {
        const reason = e.reason;
        report({
            message: reason?.message ? String(reason.message) : String(reason),
            source:  'unhandledrejection',
            context: reason?.stack || null,
        });
    });
})();
</script>
    @if ($vendorInsideTenant)
        <div class="fixed bottom-0 inset-x-0 z-50 bg-amber-400 border-t border-amber-500 shadow-lg">
            <div class="px-6 h-14 flex items-center justify-between">
                <span class="text-sm font-semibold text-amber-950">
                    Вы работаете в аккаунте «{{ $vendorInsideTenant }}» как владелец системы. Это не ваша фирма.
                    @if ($vendorActingAs)
                        <span class="font-normal text-amber-900">Вошли как {{ $vendorActingAs }} — видно и можно ровно то, что доступно ему.</span>
                    @endif
                </span>
                <form action="{{ route('vendor.leave') }}" method="POST">
                    @csrf
                    <button type="submit"
                            class="px-4 py-2 rounded-lg text-xs font-semibold text-amber-50 bg-amber-900 hover:bg-amber-950 transition-colors">
                        Выйти из аккаунта
                    </button>
                </form>
            </div>
        </div>
    @endif

    <div class="flex min-h-screen">
        <!-- Sidebar -->
        <aside class="w-72 bg-white border-r border-slate-200/80 flex flex-col fixed h-full shadow-sm">
            <!-- Logo -->
            @php
                // Знак системы — общий для всех, название рядом — своей фирмы:
                // аккаунтов много, и по одному логотипу Kubik не понять,
                // в чьих данных находишься.
                $currentTenant     = auth('employee')->user()?->tenant;
                $currentTenantName = $currentTenant?->name;
            @endphp
            <div class="h-16 flex items-center px-6 border-b border-slate-100">
                <a href="{{ route('employees.index') }}" class="flex items-center gap-3 group min-w-0">
                    {{-- Вертикальный знак: куб сверху, «Kubik» под ним. Выше h-12 не берём —
                         шапка меню ровно 64px и должна совпадать по высоте с шапкой страницы справа. --}}
                    <img src="{{ asset('images/kubik-vertical.svg') }}" alt="Kubik"
                         class="h-12 w-auto flex-shrink-0 transition-transform duration-300 group-hover:scale-105">
                    @if ($currentTenantName)
                        <span class="h-6 w-px bg-slate-200 flex-shrink-0"></span>
                        {{-- Длинное название не должно ломать колонку: обрезаем, полное — в подсказке --}}
                        <span title="{{ $currentTenantName }}"
                              class="text-sm text-slate-500 truncate">{{ $currentTenantName }}</span>
                    @endif
                </a>
            </div>

            <!-- Navigation -->
            <nav class="flex-1 px-4 py-6 space-y-1.5 overflow-y-auto">
                @php
                    $sidebarModules = \App\Models\Module::active()->ordered()->get();
                    $currentEmployee = auth('employee')->user();

                    $moduleIcons = [
                        'employees' => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M12 4.354a4 4 0 110 5.292M15 21H3v-1a6 6 0 0112 0v1zm0 0h6v-1a6 6 0 00-9-5.197M13 7a4 4 0 11-8 0 4 4 0 018 0z" />',
                        'clients' => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M19 21V5a2 2 0 00-2-2H7a2 2 0 00-2 2v16m14 0h2m-2 0h-5m-9 0H3m2 0h5M9 7h1m-1 4h1m4-4h1m-1 4h1m-5 10v-5a1 1 0 011-1h2a1 1 0 011 1v5m-4 0h4" />',
                        'buhsmeta' => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M9 7h6m0 10v-3m-3 3h.01M9 17h.01M9 14h.01M12 14h.01M15 11h.01M12 11h.01M9 11h.01M7 21h10a2 2 0 002-2V5a2 2 0 00-2-2H7a2 2 0 00-2 2v14a2 2 0 002 2z" />',
                        'buhtasks' => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2m-3 7h3m-3 4h3m-6-4h.01M9 16h.01" />',
                        'audit' => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M9 12l2 2 4-4m5.618-4.016A11.955 11.955 0 0112 2.944a11.955 11.955 0 01-8.618 3.04A12.02 12.02 0 003 9c0 5.591 3.824 10.29 9 11.622 5.176-1.332 9-6.03 9-11.622 0-1.042-.133-2.052-.382-3.016z" />',
                        'settlements' => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M17 9V7a2 2 0 00-2-2H5a2 2 0 00-2 2v6a2 2 0 002 2h2m2 4h10a2 2 0 002-2v-6a2 2 0 00-2-2H9a2 2 0 00-2 2v6a2 2 0 002 2zm7-5a2 2 0 11-4 0 2 2 0 014 0z" />',
                        'settings' =>'<path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M10.325 4.317c.426-1.756 2.924-1.756 3.35 0a1.724 1.724 0 002.573 1.066c1.543-.94 3.31.826 2.37 2.37a1.724 1.724 0 001.065 2.572c1.756.426 1.756 2.924 0 3.35a1.724 1.724 0 00-1.066 2.573c.94 1.543-.826 3.31-2.37 2.37a1.724 1.724 0 00-2.572 1.065c-.426 1.756-2.924 1.756-3.35 0a1.724 1.724 0 00-2.573-1.066c-1.543.94-3.31-.826-2.37-2.37a1.724 1.724 0 00-1.065-2.572c-1.756-.426-1.756-2.924 0-3.35a1.724 1.724 0 001.066-2.573c-.94-1.543.826-3.31 2.37-2.37.996.608 2.296.07 2.572-1.065z" /><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z" />',
                    ];

                    // Модули с готовыми маршрутами
                    $activeRoutes = ['employees', 'clients', 'buhsmeta', 'buhtasks', 'audit', 'settlements'];
                @endphp

                {{-- Микромир: первым пунктом, это личная страница. Вендор всегда,
                     сотрудники по флагу фирмы (microworld:access). --}}
                @if(\App\Http\Controllers\MicroworldController::visible())
                    <a href="{{ route('microworld.index') }}"
                       class="flex items-center px-4 py-3 rounded-xl text-sm font-medium transition-all duration-200
                              @if(request()->routeIs('microworld.*'))
                                  bg-gradient-to-r from-violet-500 to-indigo-600 text-white shadow-lg shadow-indigo-500/25
                              @else
                                  text-slate-600 hover:bg-slate-100 hover:text-slate-900
                              @endif">
                        <svg class="w-5 h-5 mr-3 transition-transform duration-200" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M16 7a4 4 0 11-8 0 4 4 0 018 0zM12 14a7 7 0 00-7 7h14a7 7 0 00-7-7z" />
                        </svg>
                        Микромир
                    </a>
                @endif

                {{-- Фото рабочего дня: пока только вендор, сотрудникам по флагу фирмы (work-photo:access). --}}
                @if(\App\Http\Controllers\WorkPhotoController::visible())
                    <a href="{{ route('work-photo.index') }}"
                       class="flex items-center px-4 py-3 rounded-xl text-sm font-medium transition-all duration-200
                              @if(request()->routeIs('work-photo.*'))
                                  bg-gradient-to-r from-violet-500 to-indigo-600 text-white shadow-lg shadow-indigo-500/25
                              @else
                                  text-slate-600 hover:bg-slate-100 hover:text-slate-900
                              @endif">
                        <svg class="w-5 h-5 mr-3 transition-transform duration-200" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M6.827 6.175A2.31 2.31 0 015.186 7.23c-.38.054-.757.112-1.134.175C2.999 7.58 2.25 8.507 2.25 9.574V18a2.25 2.25 0 002.25 2.25h15A2.25 2.25 0 0021.75 18V9.574c0-1.067-.75-1.994-1.802-2.169a47.865 47.865 0 00-1.134-.175 2.31 2.31 0 01-1.64-1.055l-.822-1.316a2.192 2.192 0 00-1.736-1.039 48.774 48.774 0 00-5.232 0 2.192 2.192 0 00-1.736 1.039l-.821 1.316z" />
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M16.5 12.75a4.5 4.5 0 11-9 0 4.5 4.5 0 019 0z" />
                        </svg>
                        Фото рабочего дня
                    </a>
                @endif

                @foreach($sidebarModules as $module)
                    @php
                        $hasAccess = $currentEmployee && $currentEmployee->hasAccessToModule($module->name);
                        $isActive = request()->routeIs($module->route . '.*');
                        $hasRoute = in_array($module->name, $activeRoutes);
                    @endphp
                    @if($module->name === 'settings') @continue @endif
                    {{-- Расчёты с клиентами: пока фирме не открыли, видит только вендор (SettlementsAccess) --}}
                    @if($module->name === \App\Models\Module::SETTLEMENTS)
                        @php $hasAccess = \App\Services\Settlements\SettlementsAccess::canUse($currentEmployee); @endphp
                        @if(!$hasAccess) @continue @endif
                    @endif
                    {{-- Аудит пока только для руководителя (админ — служебный доступ) --}}
                    @if($module->name === 'audit' && !($currentEmployee && ($currentEmployee->isManager() || $currentEmployee->isAdmin()))) @continue @endif

                    @if($hasAccess)
                        @if($hasRoute)
                            <a href="{{ route($module->route . '.index') }}"
                               class="flex items-center px-4 py-3 rounded-xl text-sm font-medium transition-all duration-200
                                      @if($isActive)
                                          bg-gradient-to-r from-violet-500 to-indigo-600 text-white shadow-lg shadow-indigo-500/25
                                      @else
                                          text-slate-600 hover:bg-slate-100 hover:text-slate-900
                                      @endif">
                                <svg class="w-5 h-5 mr-3 transition-transform duration-200" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                    {!! $moduleIcons[$module->name] ?? '' !!}
                                </svg>
                                {{ $module->display_name }}
                                @if($module->name === 'buhtasks' && ($sidebarUrgentCount ?? 0) > 0)
                                    <span class="ml-auto inline-flex items-center justify-center min-w-[20px] h-5 px-1.5 text-xs font-bold text-white bg-red-500 rounded-full">
                                        {{ $sidebarUrgentCount > 99 ? '99+' : $sidebarUrgentCount }}
                                    </span>
                                @endif
                            </a>
                        @else
                            <div class="flex items-center px-4 py-3 rounded-xl text-sm font-medium text-slate-400 cursor-not-allowed transition-all duration-200">
                                <svg class="w-5 h-5 mr-3" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                    {!! $moduleIcons[$module->name] ?? '' !!}
                                </svg>
                                {{ $module->display_name }}
                                <span class="ml-auto text-xs bg-slate-100 text-slate-500 px-2 py-1 rounded-lg font-normal">Скоро</span>
                            </div>
                        @endif
                    @endif
                @endforeach

                {{-- Дашборд руководителя: вне системы модулей, виден только роли manager --}}
                @if($currentEmployee && $currentEmployee->isManager())
                    <a href="{{ route('dashboard.index') }}"
                       class="flex items-center px-4 py-3 rounded-xl text-sm font-medium transition-all duration-200
                              @if(request()->routeIs('dashboard.*'))
                                  bg-gradient-to-r from-violet-500 to-indigo-600 text-white shadow-lg shadow-indigo-500/25
                              @else
                                  text-slate-600 hover:bg-slate-100 hover:text-slate-900
                              @endif">
                        <svg class="w-5 h-5 mr-3 transition-transform duration-200" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M9 19v-6a2 2 0 00-2-2H5a2 2 0 00-2 2v6a2 2 0 002 2h2a2 2 0 002-2zm0 0V9a2 2 0 012-2h2a2 2 0 012 2v10m-6 0a2 2 0 002 2h2a2 2 0 002-2m0 0V5a2 2 0 012-2h2a2 2 0 012 2v14a2 2 0 01-2 2h-2a2 2 0 01-2-2z" />
                        </svg>
                        Руководитель
                    </a>
                @endif

                {{-- Закрытие месяца: вендор всегда, руководитель по флагу фирмы (month-closing:access). --}}
                @if(\App\Http\Controllers\MonthClosingController::visible())
                    <a href="{{ route('month-closing.index') }}"
                       class="flex items-center px-4 py-3 rounded-xl text-sm font-medium transition-all duration-200
                              @if(request()->routeIs('month-closing.*'))
                                  bg-gradient-to-r from-violet-500 to-indigo-600 text-white shadow-lg shadow-indigo-500/25
                              @else
                                  text-slate-600 hover:bg-slate-100 hover:text-slate-900
                              @endif">
                        <svg class="w-5 h-5 mr-3 transition-transform duration-200" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2zm4-5l2 2 4-4" />
                        </svg>
                        Закрытие месяца
                    </a>
                @endif

                {{-- Автоаудит видят владелец системы, зашедший в фирму, и руководитель фирмы,
                     которой страницу открыли. Остальным пункта нет, а страница отвечает 404. --}}
                @if(\App\Support\Impersonation::isActive() || ($currentEmployee && $currentEmployee->canSeeAutoAudit()))
                    <a href="{{ route('auto-audit.index') }}"
                       class="flex items-center px-4 py-3 rounded-xl text-sm font-medium transition-all duration-200
                              @if(request()->routeIs('auto-audit.*'))
                                  bg-gradient-to-r from-violet-500 to-indigo-600 text-white shadow-lg shadow-indigo-500/25
                              @else
                                  text-slate-600 hover:bg-slate-100 hover:text-slate-900
                              @endif">
                        <svg class="w-5 h-5 mr-3 transition-transform duration-200" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                            {!! $moduleIcons['audit'] !!}
                        </svg>
                        Автоаудит
                    </a>
                @endif

                @if($currentEmployee && $currentEmployee->hasAccessToModule('settings'))
                    <div class="pt-4 mt-4 border-t border-slate-100">
                        <p class="px-4 mb-2 text-xs font-semibold text-slate-400 uppercase tracking-wider">Администрирование</p>
                        <a href="{{ route('settings.index') }}"
                           class="flex items-center px-4 py-3 rounded-xl text-sm font-medium transition-all duration-200
                                  @if(request()->routeIs('settings.*'))
                                      bg-gradient-to-r from-violet-500 to-indigo-600 text-white shadow-lg shadow-indigo-500/25
                                  @else
                                      text-slate-600 hover:bg-slate-100 hover:text-slate-900
                                  @endif">
                            <svg class="w-5 h-5 mr-3 transition-transform duration-200" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                {!! $moduleIcons['settings'] !!}
                            </svg>
                            Настройки
                        </a>
                    </div>
                @endif
            </nav>

            <!-- Support Block -->
            <div class="px-4 py-4 border-t border-slate-100">
                <div class="bg-gradient-to-br from-slate-50 to-slate-100 rounded-2xl p-4 border border-slate-200/50">
                    <div class="flex items-center mb-3">
                        <div class="w-8 h-8 bg-gradient-to-br from-violet-100 to-indigo-100 rounded-lg flex items-center justify-center mr-3">
                            <svg class="w-4 h-4 text-indigo-600" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M18.364 5.636l-3.536 3.536m0 5.656l3.536 3.536M9.172 9.172L5.636 5.636m3.536 9.192l-3.536 3.536M21 12a9 9 0 11-18 0 9 9 0 0118 0zm-5 0a4 4 0 11-8 0 4 4 0 018 0z" />
                            </svg>
                        </div>
                        <span class="text-sm font-semibold text-slate-700">Техподдержка</span>
                    </div>
                    <p class="text-xs text-slate-500 mb-3 leading-relaxed">Возникли вопросы? Мы готовы помочь!</p>
                    <button disabled class="w-full text-center bg-slate-200 text-slate-400 text-sm font-medium py-2.5 px-4 rounded-xl cursor-not-allowed transition-all duration-200">
                        Написать
                    </button>
                </div>
            </div>
        </aside>

        {{-- Main Content.
             min-w-0 обязателен: без него флекс-колонка не может стать уже своего содержимого,
             и широкая таблица (например, справочник БП) распирает страницу целиком — вбок
             уезжает вся вёрстка вместе с меню. С ним прокручивается только сам широкий блок. --}}
        <div class="flex-1 min-w-0 ml-72 flex flex-col">
            <!-- Header -->
            {{-- z-40, а не z-10: шапка со своим z-index создаёт слой, и всё внутри неё,
                 включая меню профиля, живёт внутри этого слоя. С z-10 закреплённая
                 строка заголовков широких таблиц (у неё z-20, у угловой ячейки z-30)
                 перекрывала раскрытое меню. Выше только модалки, они на z-50. --}}
            <header class="h-16 bg-white/80 backdrop-blur-xl border-b border-slate-200/50 flex items-center justify-between px-6 sticky top-0 z-40">
                <div>
                    <h1 class="text-lg font-semibold text-slate-800">@yield('page-title', 'Kubik')</h1>
                </div>
                <div class="flex items-center space-x-4">
                    @auth('employee')
                        {{-- Идущий таймер БухЗадачника. Виден на любой странице, чтобы о запущенной
                             задаче нельзя было забыть: забытый таймер набивает часы по задаче. --}}
                        @if(auth('employee')->user()->hasAccessToModule('buhtasks'))
                            <div x-data="runningClock()" x-show="task" style="display:none"
                                 class="relative flex items-center gap-2 pl-3 pr-1 py-1 rounded-xl bg-indigo-50 border border-indigo-100">
                                <span class="w-2 h-2 rounded-full bg-indigo-500 animate-pulse"></span>
                                <a href="{{ route('buhtasks.index') }}"
                                   class="text-sm text-indigo-700 max-w-xs truncate"
                                   :title="task ? task.name + (task.client_name ? ' · ' + task.client_name : '') : ''"
                                   x-text="task?.name"></a>
                                {{-- Время ведёт на «Фото рабочего дня» за сегодня (этап 3а), если страница открыта --}}
                                @if (\App\Http\Controllers\WorkPhotoController::visible())
                                    <a href="{{ route('work-photo.index', ['view' => 'me']) }}" title="Фото рабочего дня: как прошёл ваш день"
                                       class="text-sm font-mono tabular-nums text-indigo-600 hover:text-indigo-800 hover:underline" x-text="clock" data-clock-photo></a>
                                @else
                                    <span class="text-sm font-mono tabular-nums text-indigo-600" x-text="clock"></span>
                                @endif
                                <button type="button" @click="pause()" :disabled="busy" title="Пауза"
                                        class="w-7 h-7 flex items-center justify-center rounded-lg text-indigo-500 hover:bg-indigo-100 transition-colors">
                                    <svg class="w-4 h-4" fill="currentColor" viewBox="0 0 24 24"><path d="M7 5h3v14H7zM14 5h3v14h-3z"/></svg>
                                </button>
                                {{-- Завершить отсюда же: после паузы задача уходит из виду, и её ищут по списку. --}}
                                <button type="button" @click="confirming = true; problem = null" :disabled="busy" title="Завершить"
                                        class="w-7 h-7 flex items-center justify-center rounded-lg text-emerald-600 hover:bg-emerald-100 transition-colors">
                                    <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7"/></svg>
                                </button>

                                {{-- Окно как на странице задач («Начать выполнение задачи?»). Выносим в body:
                                     у шапки размытый фон, и внутри неё окно обрезалось бы её краями. --}}
                                <template x-teleport="body">
                                    <div x-show="confirming || problem"
                                         x-transition:enter="ease-out duration-200" x-transition:enter-start="opacity-0" x-transition:enter-end="opacity-100"
                                         x-transition:leave="ease-in duration-150" x-transition:leave-start="opacity-100" x-transition:leave-end="opacity-0"
                                         class="fixed inset-0 z-[60] flex items-center justify-center bg-black/40"
                                         @click.self="confirming = false; problem = null"
                                         @keydown.escape.window="confirming = false; problem = null"
                                         style="display:none">
                                        <div class="bg-white rounded-2xl shadow-2xl w-full max-w-sm mx-4 p-6">
                                            <div class="flex items-start gap-4">
                                                <div class="flex-shrink-0 w-11 h-11 rounded-full flex items-center justify-center"
                                                     :class="problem ? 'bg-amber-100' : 'bg-emerald-100'">
                                                    <svg x-show="!problem" class="w-5 h-5 text-emerald-600" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7"/></svg>
                                                    <svg x-show="problem" class="w-5 h-5 text-amber-600" fill="currentColor" viewBox="0 0 20 20"><path fill-rule="evenodd" d="M8.257 3.099c.765-1.36 2.722-1.36 3.486 0l5.58 9.92c.75 1.334-.213 2.98-1.742 2.98H4.42c-1.53 0-2.493-1.646-1.743-2.98l5.58-9.92zM11 13a1 1 0 11-2 0 1 1 0 012 0zm-1-8a1 1 0 00-1 1v3a1 1 0 002 0V6a1 1 0 00-1-1z" clip-rule="evenodd"/></svg>
                                                </div>
                                                <div class="flex-1 min-w-0">
                                                    <h3 class="text-base font-semibold text-slate-800"
                                                        x-text="problem ? 'Задачу не удалось завершить' : 'Завершить задачу?'"></h3>
                                                    <p class="mt-1 text-sm text-slate-500"
                                                       x-text="problem ? problem.message : '«' + (task?.name || '') + '»' + (task?.client_name ? ', ' + task.client_name : '')"></p>
                                                </div>
                                            </div>
                                            <div class="flex gap-3 mt-6">
                                                <button type="button" @click="confirming = false; problem = null"
                                                        class="flex-1 py-2.5 px-4 border border-slate-200 text-slate-600 text-sm font-medium rounded-xl hover:bg-slate-50 transition-colors"
                                                        x-text="problem ? 'Закрыть' : 'Отмена'"></button>
                                                <button type="button" x-show="!problem" @click="complete()" :disabled="busy"
                                                        class="flex-1 py-2.5 px-4 bg-emerald-600 text-white text-sm font-medium rounded-xl hover:bg-emerald-700 transition-colors">
                                                    Завершить
                                                </button>
                                                <a x-show="problem" :href="problem?.url"
                                                   class="flex-1 py-2.5 px-4 bg-indigo-600 text-white text-sm font-medium rounded-xl hover:bg-indigo-700 transition-colors text-center">
                                                    Открыть задачу
                                                </a>
                                            </div>
                                        </div>
                                    </div>
                                </template>
                            </div>
                        @endif

                        {{-- Помощь. Кнопка рядом с профилем: справка лежит в отдельном
                             лейауте и обратно в систему не возвращает, поэтому открываем
                             её новой вкладкой, чтобы работа на текущем экране не терялась.
                             Пункт пока один, меню заведено сразу под несколько. --}}
                        <div class="relative" x-data="{ helpOpen: false }">
                            <button @click="helpOpen = !helpOpen"
                                    type="button"
                                    title="Нужна помощь?"
                                    class="w-9 h-9 flex items-center justify-center rounded-xl text-slate-400 hover:bg-slate-100 hover:text-slate-600 transition-all duration-200 focus:outline-none focus:ring-2 focus:ring-indigo-500/20"
                                    :class="{ 'bg-slate-100 text-slate-600': helpOpen }">
                                <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M12 9v3.75m0 3.75h.007v.008H12v-.008zM21 12a9 9 0 11-18 0 9 9 0 0118 0z" />
                                </svg>
                            </button>

                            <div x-show="helpOpen"
                                 x-transition:enter="transition ease-out duration-200"
                                 x-transition:enter-start="opacity-0 translate-y-2 scale-95"
                                 x-transition:enter-end="opacity-100 translate-y-0 scale-100"
                                 x-transition:leave="transition ease-in duration-150"
                                 x-transition:leave-start="opacity-100 translate-y-0 scale-100"
                                 x-transition:leave-end="opacity-0 translate-y-2 scale-95"
                                 @click.away="helpOpen = false"
                                 class="absolute right-0 mt-2 w-56 bg-white rounded-2xl shadow-xl shadow-slate-200/50 border border-slate-200/50 py-2 z-50"
                                 style="display: none;">
                                <p class="px-4 pt-1 pb-2 text-xs font-semibold uppercase tracking-wide text-slate-400">Нужна помощь?</p>
                                <a href="{{ route('docs.index') }}"
                                   target="_blank"
                                   rel="noopener"
                                   @click="helpOpen = false"
                                   class="flex items-center px-4 py-2.5 text-sm text-slate-600 hover:bg-slate-50 hover:text-slate-900 transition-colors duration-150">
                                    <svg class="w-4 h-4 mr-3 text-slate-400" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M12 6.042A8.967 8.967 0 006 3.75c-1.052 0-2.062.18-3 .512v14.25A8.987 8.987 0 016 18c2.305 0 4.408.867 6 2.292m0-14.25a8.966 8.966 0 016-2.292c1.052 0 2.062.18 3 .512v14.25A8.987 8.987 0 0018 18a8.967 8.967 0 00-6 2.292m0-14.25v14.25" />
                                    </svg>
                                    Документация
                                </a>
                            </div>
                        </div>

                        <!-- Profile Dropdown -->
                        <div class="relative" x-data="{ open: false }">
                            <button @click="open = !open"
                                    class="flex items-center space-x-3 p-2 rounded-xl hover:bg-slate-100 transition-all duration-200 focus:outline-none focus:ring-2 focus:ring-indigo-500/20">
                                <div class="w-9 h-9 bg-gradient-to-br from-violet-500 to-indigo-600 rounded-xl flex items-center justify-center shadow-lg shadow-indigo-500/20">
                                    <span class="text-sm font-semibold text-white">
                                        {{ mb_substr(auth('employee')->user()->full_name, 0, 1) }}
                                    </span>
                                </div>
                                <div class="text-left hidden sm:block">
                                    <p class="text-sm font-medium text-slate-700">{{ auth('employee')->user()->full_name }}</p>
                                    <p class="text-xs text-slate-400">{{ auth('employee')->user()->position ?? 'Сотрудник' }}</p>
                                </div>
                                <svg class="w-4 h-4 text-slate-400 transition-transform duration-200" :class="{ 'rotate-180': open }" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7" />
                                </svg>
                            </button>

                            <!-- Dropdown Menu -->
                            <div x-show="open"
                                 x-transition:enter="transition ease-out duration-200"
                                 x-transition:enter-start="opacity-0 translate-y-2 scale-95"
                                 x-transition:enter-end="opacity-100 translate-y-0 scale-100"
                                 x-transition:leave="transition ease-in duration-150"
                                 x-transition:leave-start="opacity-100 translate-y-0 scale-100"
                                 x-transition:leave-end="opacity-0 translate-y-2 scale-95"
                                 @click.away="open = false"
                                 class="absolute right-0 mt-2 w-56 bg-white rounded-2xl shadow-xl shadow-slate-200/50 border border-slate-200/50 py-2 z-50"
                                 style="display: none;">
                                <div class="px-4 py-3 border-b border-slate-100">
                                    <p class="text-sm font-medium text-slate-700">{{ auth('employee')->user()->full_name }}</p>
                                    <p class="text-xs text-slate-400 mt-0.5">{{ auth('employee')->user()->email }}</p>
                                </div>
                                <div class="py-2">
                                    <a href="#" class="flex items-center px-4 py-2.5 text-sm text-slate-600 hover:bg-slate-50 hover:text-slate-900 transition-colors duration-150">
                                        <svg class="w-4 h-4 mr-3 text-slate-400" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M16 7a4 4 0 11-8 0 4 4 0 018 0zM12 14a7 7 0 00-7 7h14a7 7 0 00-7-7z" />
                                        </svg>
                                        Мой профиль
                                    </a>
                                    <a href="#" class="flex items-center px-4 py-2.5 text-sm text-slate-600 hover:bg-slate-50 hover:text-slate-900 transition-colors duration-150">
                                        <svg class="w-4 h-4 mr-3 text-slate-400" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M10.325 4.317c.426-1.756 2.924-1.756 3.35 0a1.724 1.724 0 002.573 1.066c1.543-.94 3.31.826 2.37 2.37a1.724 1.724 0 001.065 2.572c1.756.426 1.756 2.924 0 3.35a1.724 1.724 0 00-1.066 2.573c.94 1.543-.826 3.31-2.37 2.37a1.724 1.724 0 00-2.572 1.065c-.426 1.756-2.924 1.756-3.35 0a1.724 1.724 0 00-2.573-1.066c-1.543.94-3.31-.826-2.37-2.37a1.724 1.724 0 00-1.065-2.572c-1.756-.426-1.756-2.924 0-3.35a1.724 1.724 0 001.066-2.573c-.94-1.543.826-3.31 2.37-2.37.996.608 2.296.07 2.572-1.065z" />
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z" />
                                        </svg>
                                        Настройки
                                    </a>
                                </div>
                                <div class="border-t border-slate-100 pt-2">
                                    <form action="{{ route('logout') }}" method="POST">
                                        @csrf
                                        <button type="submit" class="flex items-center w-full px-4 py-2.5 text-sm text-red-600 hover:bg-red-50 transition-colors duration-150">
                                            <svg class="w-4 h-4 mr-3" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M17 16l4-4m0 0l-4-4m4 4H7m6 4v1a3 3 0 01-3 3H6a3 3 0 01-3-3V7a3 3 0 013-3h4a3 3 0 013 3v1" />
                                            </svg>
                                            Выйти
                                        </button>
                                    </form>
                                </div>
                            </div>
                        </div>
                    @endauth
                </div>
            </header>

            <!-- Page Content -->
            <main class="flex-1 p-6">
                @if(session('success'))
                    <div class="mb-6 rounded-2xl bg-emerald-50 border border-emerald-200/50 p-4 alert-animate">
                        <div class="flex items-center">
                            <div class="flex-shrink-0">
                                <div class="w-8 h-8 bg-emerald-100 rounded-xl flex items-center justify-center">
                                    <svg class="h-4 w-4 text-emerald-600" viewBox="0 0 20 20" fill="currentColor">
                                        <path fill-rule="evenodd" d="M10 18a8 8 0 100-16 8 8 0 000 16zm3.707-9.293a1 1 0 00-1.414-1.414L9 10.586 7.707 9.293a1 1 0 00-1.414 1.414l2 2a1 1 0 001.414 0l4-4z" clip-rule="evenodd" />
                                    </svg>
                                </div>
                            </div>
                            <div class="ml-4">
                                <p class="text-sm font-medium text-emerald-800">{{ session('success') }}</p>
                            </div>
                        </div>
                    </div>
                @endif

                {{-- Ошибки валидации: без этого блока форма молча возвращала на страницу,
                     и выглядело так, будто действие прошло, хотя ничего не сохранилось --}}
                @if($errors->any())
                    <div class="mb-6 rounded-2xl bg-red-50 border border-red-200/50 p-4 alert-animate">
                        <div class="flex items-start">
                            <div class="flex-shrink-0">
                                <div class="w-8 h-8 bg-red-100 rounded-xl flex items-center justify-center">
                                    <svg class="h-4 w-4 text-red-600" viewBox="0 0 20 20" fill="currentColor">
                                        <path fill-rule="evenodd" d="M8.257 3.099c.765-1.36 2.722-1.36 3.486 0l5.58 9.92c.75 1.334-.213 2.98-1.742 2.98H4.42c-1.53 0-2.493-1.646-1.743-2.98l5.58-9.92zM11 13a1 1 0 11-2 0 1 1 0 012 0zm-1-8a1 1 0 00-1 1v3a1 1 0 002 0V6a1 1 0 00-1-1z" clip-rule="evenodd" />
                                    </svg>
                                </div>
                            </div>
                            <div class="ml-4">
                                <p class="text-sm font-medium text-red-800">
                                    {{ $errors->count() === 1 ? 'Не удалось сохранить' : 'Не удалось сохранить — исправьте ошибки:' }}
                                </p>
                                <ul class="mt-1 space-y-0.5">
                                    @foreach($errors->all() as $error)
                                        <li class="text-sm text-red-700">{{ $error }}</li>
                                    @endforeach
                                </ul>
                            </div>
                        </div>
                    </div>
                @endif

                @if(session('error'))
                    <div class="mb-6 rounded-2xl bg-red-50 border border-red-200/50 p-4 alert-animate">
                        <div class="flex items-center">
                            <div class="flex-shrink-0">
                                <div class="w-8 h-8 bg-red-100 rounded-xl flex items-center justify-center">
                                    <svg class="h-4 w-4 text-red-600" viewBox="0 0 20 20" fill="currentColor">
                                        <path fill-rule="evenodd" d="M10 18a8 8 0 100-16 8 8 0 000 16zM8.707 7.293a1 1 0 00-1.414 1.414L8.586 10l-1.293 1.293a1 1 0 101.414 1.414L10 11.414l1.293 1.293a1 1 0 001.414-1.414L11.414 10l1.293-1.293a1 1 0 00-1.414-1.414L10 8.586 8.707 7.293z" clip-rule="evenodd" />
                                    </svg>
                                </div>
                            </div>
                            <div class="ml-4">
                                <p class="text-sm font-medium text-red-800">{{ session('error') }}</p>
                            </div>
                        </div>
                    </div>
                @endif

                @yield('content')
            </main>
        </div>
    </div>

    {{-- ===== УВЕДОМЛЕНИЯ О ЗАДАЧАХ =====
         Карточка снизу справа на любой странице ERP: сотруднику поручили задачу или
         вернули работу на доработку. Такое легко пропустить — поручённая задача просто
         появляется среди прочих, а возврат виден, только если открыть список.
         Висит, пока не нажать «Понятно»; отметка о просмотре хранится на сервере,
         поэтому с другого компьютера уведомление заново не всплывёт. --}}
    {{-- style="display:none" (а не x-cloak): у проекта нет правила [x-cloak], а Alpine
         тянется с CDN — глобальное правило прятало бы содержимое страниц, не дождавшись его. --}}
    {{-- init() вызывается Alpine сам: с x-init="init()" он срабатывал дважды и заводил
         два опроса вместо одного. --}}
    <div x-data="taskAlerts()" x-show="items.length > 0" style="display:none"
         class="fixed bottom-4 right-4 z-[70] w-full max-w-sm"
         x-transition:enter="ease-out duration-300"
         x-transition:enter-start="opacity-0 translate-y-4"
         x-transition:enter-end="opacity-100 translate-y-0">
        <div class="bg-white rounded-2xl shadow-2xl border border-slate-200 overflow-hidden">
            <div class="flex items-start gap-3 px-5 pt-4 pb-3">
                <span class="flex-shrink-0 w-9 h-9 rounded-full bg-indigo-100 text-indigo-600 inline-flex items-center justify-center">
                    <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 17h5l-1.405-1.405A2.032 2.032 0 0118 14.158V11a6.002 6.002 0 00-4-5.659V5a2 2 0 10-4 0v.341C7.67 6.165 6 8.388 6 11v3.159c0 .538-.214 1.055-.595 1.436L4 17h5m6 0v1a3 3 0 11-6 0v-1h6z"/></svg>
                </span>
                <div class="flex-1 min-w-0">
                    <p class="text-sm font-semibold text-slate-800" x-text="headline"></p>
                    <p class="text-xs text-slate-400 mt-0.5">Появится снова, пока не нажмёте «Понятно»</p>
                </div>
                <button @click="dismiss()" class="text-slate-300 hover:text-slate-500 transition-colors" title="Понятно">
                    <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/></svg>
                </button>
            </div>

            {{-- Список: не больше пяти строк, остальное свёрнуто в «и ещё N» --}}
            <div class="px-5 pb-1 max-h-64 overflow-y-auto divide-y divide-slate-100">
                <template x-for="a in items.slice(0, 5)" :key="a.key">
                    <div class="py-2.5">
                        <div class="flex items-center gap-2 flex-wrap">
                            <span class="inline-flex items-center px-1.5 py-0.5 rounded text-[11px] font-medium"
                                  :class="badgeClass(a)"
                                  x-text="badgeLabel(a)"></span>
                            <span class="text-sm font-medium text-slate-700" x-text="a.name"></span>
                        </div>
                        <p class="text-xs text-slate-400 mt-0.5">
                            <span x-text="a.client_name || 'Без компании'"></span>
                            <span x-show="a.due_date" x-text="' · до ' + fmt(a.due_date)"></span>
                            <span x-show="a.from_name" x-text="' · ' + (a.kind === 'assigned' ? 'поручил: ' : (a.kind === 'rework' ? 'вернул: ' : 'не принял: ')) + a.from_name"></span>
                        </p>
                        {{-- Что именно исправить — главное в возврате, показываем сразу --}}
                        <p x-show="a.comment" class="text-xs text-rose-600 mt-1 line-clamp-2" x-text="a.comment"></p>
                    </div>
                </template>
                <p x-show="items.length > 5" class="py-2 text-xs text-slate-400"
                   x-text="'и ещё ' + (items.length - 5)"></p>
            </div>

            <div class="flex gap-2 px-5 py-3 bg-slate-50/70 border-t border-slate-100">
                {{-- Одни вопросы автоаудита: открываем задачник сразу с ними. --}}
                <a :href="onlyAudit ? '{{ route('buhtasks.index', ['audit' => 1]) }}' : '{{ route('buhtasks.index') }}'" @click="dismiss()"
                   class="flex-1 text-center py-2 px-3 bg-indigo-600 text-white text-sm font-medium rounded-xl hover:bg-indigo-700 transition-colors">
                    Открыть задачи
                </a>
                <button @click="dismiss()"
                        class="flex-1 py-2 px-3 border border-slate-200 text-slate-600 text-sm font-medium rounded-xl hover:bg-white transition-colors">
                    Понятно
                </button>
            </div>
        </div>
    </div>

    <script>
        /**
         * Таймер в шапке. Сервер говорит, что идёт и сколько набежало, дальше секунды
         * тикают здесь. Перезапрашиваем при возврате во вкладку и когда страница
         * БухЗадачника сообщает о старте или паузе (событие kubik-clock-changed).
         */
        function runningClock() {
            return {
                task: null,
                loadedAt: 0,
                now: Date.now(),
                busy: false,
                confirming: false,
                problem: null, // { message, url }: завершить не вышло, ведём в карточку задачи

                init() {
                    this.load();
                    setInterval(() => { this.now = Date.now(); }, 1000);
                    document.addEventListener('visibilitychange', () => { if (!document.hidden) this.load(); });
                    window.addEventListener('kubik-clock-changed', () => this.load());
                },

                async load() {
                    try {
                        const r = await fetch('{{ route('buhtasks.running') }}', { headers: { 'Accept': 'application/json' } });
                        if (!r.ok) return;
                        this.task = (await r.json()).running;
                        this.loadedAt = Date.now();
                    } catch (e) { /* сеть моргнула: покажем при следующей загрузке */ }
                },

                get clock() {
                    if (!this.task) return '';
                    const s = this.task.elapsed_seconds + Math.max(0, Math.floor((this.now - this.loadedAt) / 1000));
                    const pad = n => String(n).padStart(2, '0');
                    return `${Math.floor(s / 3600)}:${pad(Math.floor(s / 60) % 60)}:${pad(s % 60)}`;
                },

                async pause() {
                    if (!this.task || this.busy) return;
                    this.busy = true;
                    try {
                        const r = await fetch(this.task.pause_url, {
                            method: 'POST',
                            headers: {
                                'Accept': 'application/json',
                                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || '',
                            },
                        });
                        const data = await r.json().catch(() => ({}));
                        if (data.success) this.tellPage(data.log);
                    } finally {
                        this.busy = false;
                        this.load();
                    }
                },

                // Завершение теми же правилами, что кнопка в строке: нужна проверка, уйдёт
                // на проверку. Не хватает документа или галочек, задача не закроется, и мы
                // ведём в её карточку, а не оставляем человека искать её в списке.
                async complete() {
                    if (!this.task || this.busy) return;
                    this.busy = true;
                    const task = this.task;
                    try {
                        const r = await fetch(task.complete_url, {
                            method: 'POST',
                            headers: {
                                'Accept': 'application/json',
                                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || '',
                            },
                        });
                        const data = await r.json().catch(() => ({}));
                        this.confirming = false;
                        if (data.success) {
                            this.tellPage(data.log, task.type);
                        } else {
                            this.problem = {
                                message: data.message || 'Не удалось завершить задачу. Откройте её и попробуйте там.',
                                url: task.open_url,
                            };
                        }
                    } catch (e) {
                        this.confirming = false;
                        this.problem = { message: 'Нет связи с сервером. Попробуйте ещё раз.', url: task.open_url };
                    } finally {
                        this.busy = false;
                        this.load();
                    }
                },

                // Страница БухЗадачника, если открыта, покажет новое состояние на своей строке.
                tellPage(log, type = this.task?.type) {
                    window.dispatchEvent(new CustomEvent('kubik-clock-updated', { detail: { type, log } }));
                },
            };
        }

        function taskAlerts() {
            return {
                items: [],

                init() {
                    this.load();

                    // Тихий опрос: иначе сидящий весь день на одной странице узнает о задаче
                    // только после перезагрузки. 45 секунд — запрос лёгкий (пара выборок по
                    // индексу), а две минуты на практике ощущаются как «не приходит вовсе».
                    setInterval(() => this.load(), 45000);

                    // Вернулся к вкладке или переключился в окно браузера — проверяем сразу,
                    // не дожидаясь тика. Это и есть самый частый случай: человек уходил
                    // в другую программу, вернулся — уведомление уже ждёт.
                    document.addEventListener('visibilitychange', () => {
                        if (!document.hidden) this.load();
                    });
                    window.addEventListener('focus', () => this.load());
                },

                get headline() {
                    const n = this.items.length;
                    if (n === 0) return '';
                    if (n === 1) {
                        return {
                            rework: 'Задачу вернули на доработку',
                            assigned: 'Вам поручили задачу',
                            audit: 'Вопросы автоаудита',
                            audit_rejected: 'Руководитель не принял ответ',
                        }[this.items[0].kind] || 'Требует внимания';
                    }
                    // Больше одной — поводы не перечисляем, они видны в списке ниже.
                    // Единственное число сюда не попадает (n === 1 обработан выше), а больше
                    // MAX_ITEMS сервер не отдаёт, так что вариантов склонения ровно два.
                    const word = [2, 3, 4].includes(n % 10) && ![12, 13, 14].includes(n % 100) ? 'задачи' : 'задач';
                    return `${n} ${word} требуют внимания`;
                },

                // Вопросы автоаудита: «Не принято» того же цвета, что возврат, сводка своим.
                badgeClass(a) {
                    return {
                        rework: 'bg-rose-100 text-rose-700',
                        audit_rejected: 'bg-rose-100 text-rose-700',
                        audit: 'bg-violet-100 text-violet-700',
                    }[a.kind] || 'bg-indigo-100 text-indigo-700';
                },

                badgeLabel(a) {
                    return {
                        rework: 'на доработку',
                        audit_rejected: 'ответ не принят',
                        audit: 'автоаудит',
                    }[a.kind] || 'поручено';
                },

                get onlyAudit() {
                    return this.items.length > 0 && this.items.every(a => a.kind.startsWith('audit'));
                },

                fmt(date) {
                    // Пустая дата приходит у задач без срока. x-show прячет строку, но
                    // x-text Alpine считает всё равно, и без этой проверки карточка
                    // уведомлений падала с ошибкой на первой же такой задаче.
                    if (!date) return '';

                    const [y, m, d] = date.split('-');
                    return `${d}.${m}`;
                },

                async load() {
                    try {
                        const r = await fetch('{{ route('task-alerts.index') }}', {
                            headers: { 'Accept': 'application/json' },
                        });
                        if (!r.ok) return;
                        const data = await r.json();
                        this.items = data.items || [];
                    } catch (e) {
                        // Сеть отвалилась — молча ждём следующего опроса
                    }
                },

                async dismiss() {
                    const keys = this.items.map(a => a.key);
                    if (keys.length === 0) return;
                    this.items = []; // прячем сразу, не дожидаясь ответа
                    try {
                        await fetch('{{ route('task-alerts.seen') }}', {
                            method: 'POST',
                            headers: {
                                'Content-Type': 'application/json',
                                'Accept': 'application/json',
                                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || '',
                            },
                            body: JSON.stringify({ keys }),
                        });
                    } catch (e) {
                        // Не дошло — уведомление вернётся при следующем опросе, это и нужно
                    }
                },
            };
        }
    </script>

    {{-- Загрузка между страницами (04.12.2026). Бой медленный, и без знака человек не
         понимает, нажалось ли. Кубик появляется, только если страница не открылась за
         0,3 с, чтобы быстрые переходы не мигали. Ловим обычные ссылки и формы; то, что
         страница делает сама через fetch или @submit.prevent, сюда не попадает
         (defaultPrevented). Отключить на ссылке или форме: data-no-loader.
         Посмотреть без медленного сервера: добавить к адресу ?loader-demo. --}}
    <div id="kubik-page-loader" aria-hidden="true"><div><x-kubik-loader :size="44" /></div></div>
    <script>
    (function () {
        const el = document.getElementById('kubik-page-loader');
        let showTimer = null, hideTimer = null;

        function show(delay) {
            clearTimeout(showTimer); clearTimeout(hideTimer);
            showTimer = setTimeout(() => el.classList.add('is-on'), delay);
            // Навигации не случилось (файл скачался, сервер молчит): не висим вечно
            hideTimer = setTimeout(hide, 20000);
        }
        function hide() {
            clearTimeout(showTimer); clearTimeout(hideTimer);
            el.classList.remove('is-on');
        }
        window.kubikPageLoader = { show: () => show(0), hide };

        document.addEventListener('click', (e) => {
            if (e.defaultPrevented || e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) return;
            const a = e.target.closest('a[href]');
            if (!a || a.closest('[data-no-loader]') || a.hasAttribute('download')) return;
            if ((a.getAttribute('href') || '').startsWith('#')) return;
            if (a.target && a.target !== '_self') return;
            const url = new URL(a.href, location.href);
            if (url.origin !== location.origin || !/^https?:$/.test(url.protocol)) return;
            if (url.pathname === location.pathname && url.search === location.search && url.hash) return;
            if (/\/(download|export)\b/.test(url.pathname)) return;
            show(300);
        });

        document.addEventListener('submit', (e) => {
            const form = e.target;
            if (e.defaultPrevented || form.closest('[data-no-loader]')) return;
            if (form.target && form.target !== '_self') return;
            show(300);
        });

        // Назад из кэша браузера: страница вернулась вместе с включённым кубиком
        window.addEventListener('pageshow', (e) => { if (e.persisted) hide(); });

        if (new URLSearchParams(location.search).has('loader-demo')) {
            show(0);
            document.addEventListener('keydown', (e) => { if (e.key === 'Escape') hide(); });
        }
    })();
    </script>

    {{-- Общие Alpine-компоненты страниц: должны объявиться до старта Alpine ниже --}}
    @stack('scripts')

    <!-- Alpine.js for dropdown -->
    <script defer src="https://cdn.jsdelivr.net/npm/alpinejs@3.x.x/dist/cdn.min.js"></script>
</body>
</html>
