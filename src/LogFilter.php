<?php
/*
 * Created on   : Fri Dec 25 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : LogFilter.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace ERRORToolkit;

use Closure;
use stdClass;
use Throwable;

/**
 * Prozessweiter Filter für den Text von Protokollzeilen.
 *
 * Eine Anwendung hinterlegt hier eine Closure, die Text bekommt und Text
 * zurückgibt - etwa um personenbezogene Angaben zu kürzen. Die Logger dieses
 * Pakets wenden sie auf die fertige Nachricht und auf jeden Text im Kontext an,
 * bevor sie eine Zeile vergleichen (Deduplizierung) oder schreiben; ebenso der
 * Rückfall des ErrorLog-Traits ohne Logger und der ErrorHandler. Einträge
 * unterhalb der eingestellten Stufe erreichen den Filter nicht.
 *
 * Ohne Filter (Vorgabe) ändert sich nichts. Was zu kürzen ist, weiß allein die
 * Anwendung; dieses Paket kennt keine Fachregeln.
 *
 * Nicht erfasst: der Aufrufer in der Zeile (Klasse, Datei, Zeilennummer) und
 * fremde PSR-3-Logger in der LoggerRegistry (dort {@see self::apply()} in einem
 * eigenen Processor aufrufen).
 */
final class LogFilter {
    /** Steht anstelle eines Textes, den der Filter nicht verarbeiten konnte. */
    public const WITHHELD = '[text withheld: log filter failed]';

    /** @var (Closure(string): string)|null */
    private static ?Closure $filter = null;

    private static bool $running = false;

    /**
     * Setzt den Filter; null schaltet ihn ab.
     *
     * Er läuft für jede geschriebene Zeile mehrfach (Nachricht und jeder Text im
     * Kontext) und sollte entsprechend schnell sein. Protokolliert er selbst,
     * fallen diese Zeilen weg, statt ihn erneut aufzurufen.
     *
     * @param (Closure(string): string)|null $filter
     */
    public static function set(?Closure $filter): void {
        self::$filter = $filter;
    }

    /**
     * @return (Closure(string): string)|null
     */
    public static function get(): ?Closure {
        return self::$filter;
    }

    /** Ob ein Filter gesetzt ist. */
    public static function isActive(): bool {
        return self::$filter !== null;
    }

    /** Ob der Filter gerade läuft - Protokollzeilen aus ihm heraus werden verworfen. */
    public static function isRunning(): bool {
        return self::$running;
    }

    /**
     * Wendet den Filter auf einen Text an; ohne Filter kommt er unverändert zurück.
     *
     * Wirft nie. Scheitert der Filter oder liefert er keinen Text, steht
     * {@see self::WITHHELD} im Ergebnis - der ungefilterte Text gerät so nicht ins
     * Protokoll, und das Protokollieren bricht nicht ab.
     */
    public static function apply(string $text): string {
        if (self::$filter === null || $text === '') {
            return $text;
        }
        if (self::$running) {
            return self::WITHHELD;
        }

        self::$running = true;
        try {
            $filtered = self::call(self::$filter, $text);

            return is_string($filtered) ? $filtered : self::WITHHELD;
        } catch (Throwable) {
            // Auch die Meldung der Ausnahme kann den Text nennen
            return self::WITHHELD;
        } finally {
            self::$running = false;
        }
    }

    /**
     * Wendet den Filter auf alle Texte eines Kontexts an, auch verschachtelt und
     * auf Schlüssel. Objekte werden durch die Daten ersetzt, die der Logger von
     * ihnen ausgibt (JSON).
     *
     * @param array<array-key, mixed> $context
     * @return array<array-key, mixed>
     */
    public static function applyToContext(array $context): array {
        return self::$filter === null ? $context : self::filterEntries($context, self::filterValue(...));
    }

    /** Ohne Rückgabetyp der Closure ist jeder Wert möglich, deshalb mixed. */
    private static function call(Closure $filter, string $text): mixed {
        return $filter($text);
    }

    /**
     * @param array<array-key, mixed> $entries
     * @param Closure(mixed): mixed $filterValue
     * @return array<array-key, mixed>
     */
    private static function filterEntries(array $entries, Closure $filterValue): array {
        $filtered = [];
        foreach ($entries as $key => $value) {
            if (is_string($key)) {
                $name = self::apply($key);
                // Zwei Schlüssel können gefiltert gleich lauten; keiner darf den anderen verdrängen
                $key = array_key_exists($name, $filtered) ? $name . ' (' . (count($filtered) + 1) . ')' : $name;
            }
            $filtered[$key] = $filterValue($value);
        }

        return $filtered;
    }

    private static function filterValue(mixed $value): mixed {
        return match (true) {
            is_string($value) => self::apply($value),
            is_array($value) => self::filterEntries($value, self::filterValue(...)),
            // Der Umweg über JSON löst auch Rekursionen in Objekten auf
            is_object($value) => self::filterDecoded(json_decode(json_encode($value, JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR) ?: 'null')),
            default => $value,
        };
    }

    /** Wie {@see self::filterValue()}, für Werte aus json_decode() (Objekte sind dort stdClass). */
    private static function filterDecoded(mixed $value): mixed {
        return match (true) {
            is_string($value) => self::apply($value),
            is_array($value) => self::filterEntries($value, self::filterDecoded(...)),
            $value instanceof stdClass => (object) self::filterEntries((array) $value, self::filterDecoded(...)),
            default => $value,
        };
    }
}
