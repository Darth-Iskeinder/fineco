<?php

namespace App\Services;

use App\Models\Client;
use App\Models\ClientPastSchedule;
use App\Models\ClientServiceSchedule;
use App\Models\EstimateItem;
use App\Models\Service;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * Индивидуальное расписание БП у клиента: проверка, запись и ответ для страницы сметы.
 *
 * С 17.12.2026 срок из окна «изменить» записывается общей кнопкой сохранения сметы,
 * а окно только проверяет его и показывает подпись. Правила одни на оба места,
 * поэтому живут здесь, а не в контроллерах.
 */
class ClientScheduleOverride
{
    /**
     * Проверить присланное расписание и привести к виду для записи.
     * Пустая периодичность значит «расписание очищено».
     *
     * @throws \Illuminate\Validation\ValidationException
     */
    public static function validate(array $input): array
    {
        // «По запросу» дат не имеет: день срока там не спрашиваем и не требуем.
        // Срок в днях живёт в каталоге, индивидуально по клиенту он не задаётся.
        $onRequest = Service::isOnRequestKind(
            Service::kindForPeriodicity($input['periodicity'] ?? null)
        );

        $data = Validator::make($input, [
            'periodicity'   => ['nullable', 'string', 'max:100', Rule::exists('periodicities', 'name')],
            'start_month'   => ['nullable', 'array'],
            'start_month.*' => ['integer', 'min:1', 'max:12'],
            // Периодичность без дня срока = БП молча не порождает задач (см. Service::computeDueDates)
            'start_day'     => $onRequest
                ? ['nullable', 'array']
                : ['nullable', 'array', 'required_with:periodicity'],
            'start_day.*'   => ['integer', 'min:1', 'max:31'],
        ], [
            'start_day.required_with' => 'Выбрана периодичность — укажите день срока, иначе задачи по этому БП создаваться не будут.',
        ])->validate();

        return [
            'periodicity' => $data['periodicity'] ?? null,
            'start_month' => $onRequest ? null : ($data['start_month'] ?? null),
            'start_day'   => $onRequest ? null : ($data['start_day'] ?? null),
        ];
    }

    /**
     * Записать расписание; null значит «сбросить к расписанию из каталога».
     *
     * Новый срок работает со следующего месяца: прежний запоминаем до конца этого,
     * и прошлые месяцы со сданными задачами остаются как были.
     */
    public static function save(Client $client, Service $service, ?array $attrs): void
    {
        $current = ClientServiceSchedule::where('client_id', $client->id)
            ->where('service_id', $service->id)
            ->first();

        self::rememberPrevious(
            $client,
            $service,
            $service->resolveForClient($current),
            $service->resolveForClient($attrs === null ? null : new ClientServiceSchedule($attrs)),
        );

        if ($attrs === null) {
            ClientServiceSchedule::where('client_id', $client->id)
                ->where('service_id', $service->id)
                ->delete();

            return;
        }

        ClientServiceSchedule::updateOrCreate(
            ['client_id' => $client->id, 'service_id' => $service->id],
            $attrs,
        );
    }

    /**
     * Запомнить срок, который действует до конца этого месяца.
     *
     * За месяц срок могут править несколько раз: запоминаем только первый, он и был
     * настоящим, остальные не успели начать действовать. Вернули его же: смены не было.
     */
    private static function rememberPrevious(Client $client, Service $service, array $old, array $new): void
    {
        if (self::sameSchedule($old, $new)) {
            return;
        }

        $until = CarbonImmutable::now()->endOfMonth()->toDateString();

        $pending = ClientPastSchedule::where('client_id', $client->id)
            ->where('service_id', $service->id)
            ->whereDate('valid_to', $until)
            ->first();

        if ($pending) {
            if (self::sameSchedule($pending->resolved(), $new)) {
                $pending->delete();
            }

            return;
        }

        // БП ещё не было в смете: задач по прежнему сроку не существовало, помнить нечего.
        $wasInEstimate = EstimateItem::where('service_id', $service->id)
            ->whereHas('estimate', fn ($q) => $q->where('client_id', $client->id))
            ->exists();

        if (!$wasInEstimate) {
            return;
        }

        ClientPastSchedule::create([
            'client_id'   => $client->id,
            'service_id'  => $service->id,
            'periodicity' => $old['periodicity'],
            'start_month' => $old['months'],
            'start_day'   => $old['days'],
            'valid_to'    => $until,
            'changed_by'  => auth('employee')->id(),
        ]);
    }

    /** Один и тот же срок: порядок месяцев и дней не важен, у помесячных месяцы не в счёт. */
    private static function sameSchedule(array $a, array $b): bool
    {
        $norm = function (array $r): array {
            $kind   = Service::kindForPeriodicity($r['periodicity']);
            $months = in_array($kind, ['quarterly', 'yearly'], true) ? $r['months'] : [];
            $days   = $r['days'];
            sort($months);
            sort($days);

            return [$r['periodicity'] ?: null, $months, $days];
        };

        return $norm($a) === $norm($b);
    }

    /**
     * Ответ странице: расписание с учётом каталога (для формы), подписи срока и флаг
     * «индивидуально». $schedule может быть и не сохранённым: окно показывает, как будет.
     */
    public static function payload(Service $service, ?ClientServiceSchedule $schedule): array
    {
        $resolved = $service->resolveForClient($schedule);

        return [
            'success'   => true,
            'is_custom' => $schedule !== null,
            'schedule'  => [
                'periodicity' => $resolved['periodicity'] ?? '',
                'start_month' => $resolved['months'],
                'start_day'   => $resolved['days'],
            ],
            'labels'    => $service->deadlineLabelsForClient($schedule),
        ];
    }
}
