<?php

namespace App\Imports;

use App\Models\Asset;
use App\Services\FixedAssetsManager;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\ToCollection;
use Maatwebsite\Excel\Concerns\WithHeadingRow;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;

/**
 * Importa o actualiza bienes desde Excel, fila por fila.
 *
 * - Las filas con errores se omiten y se informan; el resto se importa.
 * - ASIGNADO y EN MAL ESTADO no se importan: esos estados solo los dan las tarjetas.
 * - En bienes existentes, una celda vacía conserva el dato actual, y el estado
 *   de un bien ASIGNADO o EN MAL ESTADO nunca se sobrescribe.
 */
class AssetImport implements ToCollection, WithHeadingRow
{
    public const IMPORTABLE_STATES = ['DISPONIBLE', 'DE BAJA', 'SUSTRAÍDO'];

    private const CARD_STATES = ['ASIGNADO', 'EN MAL ESTADO'];

    public int $imported = 0;

    public int $updated = 0;

    /** Bienes existentes cuyo estado del Excel se ignoró porque lo controlan sus tarjetas. */
    public int $statesKept = 0;

    /** @var string[] */
    public array $errors = [];

    /**
     * @param bool $canWriteOff Si quien importa puede marcar o revertir DE BAJA / SUSTRAÍDO.
     */
    public function __construct(private bool $canWriteOff = true)
    {
    }

    public function collection(Collection $rows): void
    {
        foreach ($rows as $index => $row) {
            $line = $index + 2; // La fila 1 son los encabezados

            $error = $this->importRow($row->toArray());

            if ($error !== null) {
                $this->errors[] = "Fila {$line}: {$error}";
            }
        }
    }

    /**
     * @return string|null Mensaje de error, o null si la fila se procesó (u omitió por vacía).
     */
    private function importRow(array $row): ?string
    {
        $sicoin = $this->text($row['sicoin'] ?? null);
        $description = $this->text($row['descripcion'] ?? $row['descripción'] ?? null);

        if ($sicoin === '' && $description === '' && $this->text($row['valor'] ?? null) === '') {
            return null; // Fila vacía
        }

        if ($sicoin === '') {
            return 'falta el SICOIN.';
        }

        $asset = Asset::firstWhere('sicoin', $sicoin);

        if (!$asset && $description === '') {
            return "falta la descripción del bien nuevo {$sicoin}.";
        }

        $attributes = [];

        if ($description !== '') {
            $attributes['description'] = $description;
        }

        foreach (['libro' => 'inventory_book', 'folio' => 'folio_number'] as $column => $field) {
            $value = $this->text($row[$column] ?? null);
            if ($value !== '') {
                $attributes[$field] = $value;
            }
        }

        $rawValue = $this->text($row['valor'] ?? $row['precio'] ?? null);
        if ($rawValue !== '') {
            $value = str_replace(['Q', 'q', ',', ' '], '', $rawValue);
            if (!is_numeric($value)) {
                return "el valor \"{$rawValue}\" no es un número.";
            }
            $attributes['value'] = $value;
        } elseif (!$asset) {
            $attributes['value'] = 0;
        }

        $category = mb_strtoupper($this->text($row['categoria'] ?? $row['categoría'] ?? null));
        if ($category !== '') {
            $attributes['category'] = $category;
        } elseif (!$asset) {
            $attributes['category'] = 'OTROS ACTIVOS';
        }

        $rawDate = $row['fecha'] ?? null;
        if ($this->text($rawDate) !== '') {
            $date = $this->parseDate($rawDate);
            if (!$date) {
                return "la fecha \"{$this->text($rawDate)}\" no es válida (use dd-mm-aaaa).";
            }
            $attributes['date'] = $date;
        } elseif (!$asset) {
            $attributes['date'] = now();
        }

        $state = $this->normalizeState($this->text($row['estado'] ?? null));
        if ($state !== '' && !in_array($state, self::IMPORTABLE_STATES, true)) {
            return "el estado \"{$state}\" no se puede importar. Use " . implode(', ', self::IMPORTABLE_STATES)
                . '; ASIGNADO y EN MAL ESTADO solo se registran mediante tarjetas.';
        }

        if (!$this->canWriteOff && $this->touchesWriteOff($asset, $state)) {
            return 'solo el encargado de activos fijos puede marcar un bien DE BAJA o SUSTRAÍDO, o revertir esos estados.';
        }

        if (!$asset) {
            Asset::create(['sicoin' => $sicoin, 'state' => $state ?: 'DISPONIBLE'] + $attributes);
            $this->imported++;

            return null;
        }

        if ($state !== '' && $state !== $asset->state) {
            if (in_array($asset->state, self::CARD_STATES, true)) {
                $this->statesKept++;
            } else {
                $attributes['state'] = $state;
            }
        }

        $asset->update($attributes);
        $this->updated++;

        return null;
    }

    private function touchesWriteOff(?Asset $asset, string $state): bool
    {
        $writeOff = FixedAssetsManager::WRITE_OFF_STATES;

        if (!$asset) {
            return in_array($state, $writeOff, true);
        }

        // El estado de un bien con tarjeta vigente se ignora al importar (ver statesKept)
        if ($state === '' || $state === $asset->state || in_array($asset->state, self::CARD_STATES, true)) {
            return false;
        }

        return in_array($state, $writeOff, true) || in_array($asset->state, $writeOff, true);
    }

    private function text(mixed $value): string
    {
        return trim((string) ($value ?? ''));
    }

    private function normalizeState(string $state): string
    {
        $state = mb_strtoupper($state);

        return $state === 'SUSTRAIDO' ? 'SUSTRAÍDO' : $state;
    }

    private function parseDate(mixed $value): ?\DateTimeInterface
    {
        try {
            if (is_numeric($value)) {
                return ExcelDate::excelToDateTimeObject($value);
            }

            $text = $this->text($value);

            foreach (['d-m-Y', 'd/m/Y', 'Y-m-d'] as $format) {
                $date = Carbon::createFromFormat('!' . $format, $text);
                if ($date && $date->format($format) === $text) {
                    return $date;
                }
            }

            return Carbon::parse($text);
        } catch (\Throwable) {
            return null;
        }
    }
}
