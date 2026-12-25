<?php
/*
 * Created on   : Fri Dec 25 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : ExceptionTrace.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace ERRORToolkit\Helper;

use Throwable;

/**
 * Aufrufspur und Kurzbeschreibung einer Exception ohne Argumentwerte.
 *
 * Throwable::getTraceAsString() und (string) $exception schreiben den Anfang jedes
 * Zeichenketten-Arguments in die Spur (Passwörter, Token, Zeileninhalte), solange
 * zend.exception_ignore_args aus ist - und das ist die Vorgabe von PHP ohne php.ini.
 * Fürs Protokoll genügen Datei, Zeile und Funktion.
 */
final class ExceptionTrace {
    /**
     * Wie Throwable::getTraceAsString(), nur ohne Argumente.
     */
    public static function toString(Throwable $exception): string {
        $lines = [];
        foreach ($exception->getTrace() as $index => $frame) {
            $location = isset($frame['file']) ? $frame['file'] . '(' . ($frame['line'] ?? 0) . ')' : '[internal function]';
            $lines[] = "#{$index} {$location}: " . ($frame['class'] ?? '') . ($frame['type'] ?? '') . $frame['function'] . '()';
        }
        $lines[] = '#' . count($lines) . ' {main}';

        return implode("\n", $lines);
    }

    /**
     * Wie (string) $exception (Klasse, Meldung, Fundstelle, Spur, vorangegangene
     * Exceptions zuerst), nur ohne Argumente.
     */
    public static function describe(Throwable $exception): string {
        $parts = [];
        for ($current = $exception; $current !== null; $current = $current->getPrevious()) {
            $message = $current->getMessage();
            array_unshift($parts, sprintf(
                "%s%s in %s:%d\nStack trace:\n%s",
                get_class($current),
                $message === '' ? '' : ": {$message}",
                $current->getFile(),
                $current->getLine(),
                self::toString($current)
            ));
        }

        return implode("\n\nNext ", $parts);
    }
}
