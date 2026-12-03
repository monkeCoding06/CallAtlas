<?php

declare(strict_types=1);

namespace CallAtlas\Import;

/**
 * data/countries.csv: which ISO 3166-1 entry contains each DXCC entity.
 * A row with an empty code is a deliberate gap (disputed territory,
 * international organisation, ...) and must say why in the note column.
 */
final class CountryMap
{
    /** @return array<int, array{iso_code: ?string, country_name: ?string}> keyed by ADIF entity number */
    public function load(string $path): array
    {
        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            throw new ImportError("Cannot read country map $path.");
        }
        try {
            $header = fgetcsv($handle, escape: '');
            if ($header !== ['adif', 'iso_code', 'country_name', 'note']) {
                throw new ImportError('countries.csv: unexpected header.');
            }
            $countries = [];
            $lineNumber = 1;
            while (($row = fgetcsv($handle, escape: '')) !== false) {
                $lineNumber++;
                if (count($row) !== 4) {
                    throw new ImportError("countries.csv line $lineNumber: expected 4 fields.");
                }
                [$adif, $iso, $name, $note] = $row;
                if (preg_match('/^[1-9]\d{0,2}$/', $adif) !== 1 || isset($countries[(int) $adif])) {
                    throw new ImportError("countries.csv line $lineNumber: invalid or repeated entity number.");
                }
                if ($iso === '') {
                    if ($name !== '' || trim($note) === '') {
                        throw new ImportError("countries.csv line $lineNumber: an unmapped entity needs an empty name and a note.");
                    }
                    $countries[(int) $adif] = ['iso_code' => null, 'country_name' => null];
                    continue;
                }
                if (preg_match('/^[A-Z]{2}$/', $iso) !== 1 || $name === '' || preg_match('//u', $name) !== 1) {
                    throw new ImportError("countries.csv line $lineNumber: invalid ISO code or country name.");
                }
                $countries[(int) $adif] = ['iso_code' => $iso, 'country_name' => $name];
            }
            return $countries;
        } finally {
            fclose($handle);
        }
    }
}
