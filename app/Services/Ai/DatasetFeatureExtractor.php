<?php

namespace App\Services\Ai;

use App\Models\Dataset;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\IOFactory;

/**
 * Maps an uploaded dataset onto the model's feature contract.
 *
 * Mirrors ai-service/qualiforge_ml/schema.py: same accepted headers, same
 * valid ranges. Rows that cannot be used are skipped and reported, never
 * silently "fixed". Leakage columns (failure-mode flags, labels) are ignored.
 */
class DatasetFeatureExtractor
{
    public const FEATURES = [
        'product_type',
        'air_temperature_k',
        'process_temperature_k',
        'rotational_speed_rpm',
        'torque_nm',
        'tool_wear_min',
    ];

    public const PRODUCT_TYPES = ['L', 'M', 'H'];

    public const VALID_RANGES = [
        'air_temperature_k' => [250.0, 400.0],
        'process_temperature_k' => [250.0, 450.0],
        'rotational_speed_rpm' => [0.0, 10000.0],
        'torque_nm' => [0.0, 200.0],
        'tool_wear_min' => [0.0, 1000.0],
    ];

    private const ALIASES = [
        'type' => 'product_type',
        'product_type' => 'product_type',
        'product type' => 'product_type',
        'quality_variant' => 'product_type',
        'air temperature [k]' => 'air_temperature_k',
        'air_temperature_k' => 'air_temperature_k',
        'air_temperature' => 'air_temperature_k',
        'process temperature [k]' => 'process_temperature_k',
        'process_temperature_k' => 'process_temperature_k',
        'process_temperature' => 'process_temperature_k',
        'rotational speed [rpm]' => 'rotational_speed_rpm',
        'rotational_speed_rpm' => 'rotational_speed_rpm',
        'rotational_speed' => 'rotational_speed_rpm',
        'torque [nm]' => 'torque_nm',
        'torque_nm' => 'torque_nm',
        'torque' => 'torque_nm',
        'tool wear [min]' => 'tool_wear_min',
        'tool_wear_min' => 'tool_wear_min',
        'tool_wear' => 'tool_wear_min',
    ];

    /** Optional identifier columns, in order of preference. */
    private const REF_COLUMNS = ['record_id', 'batch_number', 'udi', 'product id', 'product_id'];

    /**
     * Header check only – used to tell the user up-front whether a dataset
     * can be sent to the model.
     *
     * @return array{eligible: bool, missing: array<int,string>, mapped: array<string,string>}
     */
    public function eligibility(Dataset $dataset): array
    {
        $headers = $this->readHeaders($dataset);

        return $this->mapHeaders($headers);
    }

    /**
     * @return array{records: array<int, array<string, mixed>>, total_rows: int, skipped: int, skipped_examples: array<int, array>, truncated: bool}
     */
    public function extract(Dataset $dataset, int $maxRecords): array
    {
        $records = [];
        $skipped = 0;
        $examples = [];
        $total = 0;
        $truncated = false;
        $map = null;
        $refIndex = null;

        foreach ($this->rows($dataset) as $lineNo => $row) {
            if ($map === null) {
                $headerInfo = $this->mapHeaders($row);

                if (! $headerInfo['eligible']) {
                    throw new AiServiceException('rejected', 'Dataset is missing required model columns: '.implode(', ', $headerInfo['missing']).'.', [
                        'missing_columns' => $headerInfo['missing'],
                    ]);
                }

                $map = $headerInfo['index'];
                $refIndex = $headerInfo['ref_index'];

                continue;
            }

            if ($this->isEmptyRow($row)) {
                continue;
            }

            $total++;

            if (count($records) >= $maxRecords) {
                $truncated = true;

                continue;
            }

            [$record, $errors] = $this->buildRecord($row, $map);

            if ($errors) {
                $skipped++;

                if (count($examples) < 10) {
                    $examples[] = ['row' => $lineNo + 1, 'errors' => $errors];
                }

                continue;
            }

            $ref = $refIndex !== null ? trim((string) ($row[$refIndex] ?? '')) : '';
            $record = ['record_ref' => mb_substr($ref !== '' ? $ref : 'row '.($lineNo + 1), 0, 100)] + $record;
            $records[] = $record;
        }

        if ($map === null) {
            throw new AiServiceException('rejected', 'The dataset file is empty.');
        }

        return [
            'records' => $records,
            'total_rows' => $total,
            'skipped' => $skipped,
            'skipped_examples' => $examples,
            'truncated' => $truncated,
        ];
    }

    // ------------------------------------------------------------------

    private function mapHeaders(array $headers): array
    {
        $index = [];
        $refIndex = null;
        $mapped = [];

        foreach ($headers as $i => $header) {
            $key = mb_strtolower(trim((string) $header));
            $key = ltrim($key, "\u{FEFF}");

            if (isset(self::ALIASES[$key]) && ! isset($index[self::ALIASES[$key]])) {
                $index[self::ALIASES[$key]] = $i;
                $mapped[(string) $header] = self::ALIASES[$key];
            }
        }

        foreach (self::REF_COLUMNS as $refName) {
            foreach ($headers as $i => $header) {
                if (mb_strtolower(trim((string) $header)) === $refName) {
                    $refIndex = $i;

                    break 2;
                }
            }
        }

        $missing = array_values(array_diff(self::FEATURES, array_keys($index)));

        return [
            'eligible' => $missing === [],
            'missing' => $missing,
            'mapped' => $mapped,
            'index' => $index,
            'ref_index' => $refIndex,
        ];
    }

    private function buildRecord(array $row, array $map): array
    {
        $errors = [];
        $record = [];

        $type = strtoupper(trim((string) ($row[$map['product_type']] ?? '')));

        if (! in_array($type, self::PRODUCT_TYPES, true)) {
            $errors[] = 'product_type must be one of L, M, H';
        }

        $record['product_type'] = $type;

        foreach (self::VALID_RANGES as $feature => [$low, $high]) {
            $raw = trim((string) ($row[$map[$feature]] ?? ''));

            if ($raw === '' || ! is_numeric($raw)) {
                $errors[] = "{$feature} is missing or not numeric";

                continue;
            }

            $value = (float) $raw;

            if (! is_finite($value) || $value < $low || $value > $high) {
                $errors[] = "{$feature}={$raw} outside valid range [{$low}, {$high}]";

                continue;
            }

            $record[$feature] = $value;
        }

        return [$record, $errors];
    }

    private function isEmptyRow(array $row): bool
    {
        foreach ($row as $value) {
            if ($value !== null && trim((string) $value) !== '') {
                return false;
            }
        }

        return true;
    }

    private function readHeaders(Dataset $dataset): array
    {
        foreach ($this->rows($dataset) as $row) {
            return $row;
        }

        return [];
    }

    /**
     * Stream rows (header first). CSV/TXT are streamed with fgetcsv so large
     * files do not need to fit in memory; XLS/XLSX use PhpSpreadsheet.
     *
     * @return \Generator<int, array>
     */
    private function rows(Dataset $dataset): \Generator
    {
        $disk = Storage::disk($dataset->disk);

        if (! $disk->exists($dataset->stored_path)) {
            throw new AiServiceException('rejected', 'The stored dataset file could not be found.');
        }

        $path = $disk->path($dataset->stored_path);
        $ext = strtolower((string) $dataset->file_extension);

        if (in_array($ext, ['csv', 'txt'], true)) {
            $handle = fopen($path, 'rb');

            if ($handle === false) {
                throw new AiServiceException('rejected', 'The dataset file could not be opened.');
            }

            try {
                $line = 0;

                while (($row = fgetcsv($handle, 0, ',', '"', '')) !== false) {
                    if ($line === 0 && isset($row[0])) {
                        $row[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string) $row[0]);
                    }

                    yield $line++ => $row;
                }
            } finally {
                fclose($handle);
            }

            return;
        }

        $reader = IOFactory::createReaderForFile($path);
        $reader->setReadDataOnly(true);
        $spreadsheet = $reader->load($path);
        $sheet = $spreadsheet->getActiveSheet();

        $line = 0;

        foreach ($sheet->getRowIterator() as $sheetRow) {
            $cells = [];

            foreach ($sheetRow->getCellIterator() as $cell) {
                $cells[] = $cell->getValue();
            }

            yield $line++ => $cells;
        }

        $spreadsheet->disconnectWorksheets();
    }
}
