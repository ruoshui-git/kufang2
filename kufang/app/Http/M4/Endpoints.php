<?php

namespace App\Http\M4;

use App\Http\OperatorPickerEndpoints;
use App\Http\OperatorResourceEndpoints;
use App\Http\WarehouseEndpoints;
use App\Http\WorkflowEndpoints;

final class Endpoints
{
    private const WRITING_CLASSES = [
        ReportEndpoints::class,
        ExportEndpoints::class,
        MediaEndpoints::class,
        NotificationEndpoints::class,
    ];

    /** @return list<class-string<ReportEndpoints|ExportEndpoints|MediaEndpoints|NotificationEndpoints|WorkflowEndpoints|OperatorPickerEndpoints|OperatorResourceEndpoints|WarehouseEndpoints>> */
    public static function available(): array
    {
        return [...self::WRITING_CLASSES, WorkflowEndpoints::class, OperatorPickerEndpoints::class, OperatorResourceEndpoints::class, WarehouseEndpoints::class];
    }

    /** @return class-string<ReportEndpoints|ExportEndpoints|MediaEndpoints|NotificationEndpoints|WorkflowEndpoints|OperatorPickerEndpoints|OperatorResourceEndpoints|WarehouseEndpoints>|null */
    public static function forCommand(string $command): ?string
    {
        foreach (self::available() as $endpoint) {
            if (in_array($command, $endpoint::READS, true) || in_array($command, $endpoint::WRITES, true)) {
                return $endpoint;
            }
        }

        return null;
    }

    /** @return class-string<ReportEndpoints|ExportEndpoints|MediaEndpoints|NotificationEndpoints>|null */
    public static function forWrite(string $command): ?string
    {
        foreach (self::WRITING_CLASSES as $endpoint) {
            if (in_array($command, $endpoint::WRITES, true)) {
                return $endpoint;
            }
        }

        return null;
    }
}
