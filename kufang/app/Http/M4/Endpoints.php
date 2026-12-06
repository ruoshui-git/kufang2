<?php

namespace App\Http\M4;

final class Endpoints
{
    private const CLASSES = [
        ReportEndpoints::class,
        ExportEndpoints::class,
        MediaEndpoints::class,
        NotificationEndpoints::class,
    ];

    /** @return list<class-string<ReportEndpoints|ExportEndpoints|MediaEndpoints|NotificationEndpoints>> */
    public static function available(): array
    {
        return array_values(array_filter(self::CLASSES, class_exists(...)));
    }

    /** @return class-string<ReportEndpoints|ExportEndpoints|MediaEndpoints|NotificationEndpoints>|null */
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
