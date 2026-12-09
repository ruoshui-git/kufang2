<?php

namespace App\Http\M4;

use App\Http\OperatorPickerEndpoints;
use App\Http\OperatorResourceEndpoints;
use App\Http\WorkflowEndpoints;

final class Endpoints
{
    private const CLASSES = [
        ReportEndpoints::class,
        ExportEndpoints::class,
        MediaEndpoints::class,
        NotificationEndpoints::class,
        WorkflowEndpoints::class,
        OperatorPickerEndpoints::class,
        OperatorResourceEndpoints::class,
    ];

    /** @return list<class-string<ReportEndpoints|ExportEndpoints|MediaEndpoints|NotificationEndpoints|WorkflowEndpoints|OperatorPickerEndpoints|OperatorResourceEndpoints>> */
    public static function available(): array
    {
        return self::CLASSES;
    }

    /** @return class-string<ReportEndpoints|ExportEndpoints|MediaEndpoints|NotificationEndpoints|WorkflowEndpoints|OperatorPickerEndpoints|OperatorResourceEndpoints>|null */
    public static function forCommand(string $command): ?string
    {
        foreach (self::available() as $endpoint) {
            if (in_array($command, $endpoint::READS, true) || in_array($command, $endpoint::WRITES, true)) {
                return $endpoint;
            }
        }

        return null;
    }
}
