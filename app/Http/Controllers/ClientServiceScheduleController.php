<?php

namespace App\Http\Controllers;

use App\Models\Client;
use App\Models\ClientServiceSchedule;
use App\Models\Service;
use App\Services\ClientScheduleOverride;
use Illuminate\Http\Request;

/**
 * Окно «изменить» срок в смете. С 17.12.2026 оно ничего не записывает: проверяет
 * расписание и возвращает, как будет выглядеть срок. Записывает общая кнопка
 * сохранения сметы (EstimateController@save, поле schedules), чтобы любое изменение
 * в смете сохранялось одним нажатием.
 */
class ClientServiceScheduleController extends Controller
{
    public function preview(Request $request, Client $client, Service $service)
    {
        abort_unless($client->isVisibleTo(auth('employee')->user()), 403, 'Это не ваш клиент');

        if ($request->boolean('reset')) {
            return response()->json(ClientScheduleOverride::payload($service, null));
        }

        $draft = new ClientServiceSchedule(
            ClientScheduleOverride::validate($request->all())
            + ['client_id' => $client->id, 'service_id' => $service->id]
        );

        return response()->json(ClientScheduleOverride::payload($service, $draft));
    }
}
