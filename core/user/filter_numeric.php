<?php
// Only these explicit aliases are convertible. Case matters (m and M differ).
function searchUnit(string $unit): array
{
    $unit = str_replace(['µ', 'μ', 'Ω'], ['u', 'u', 'Ohms'], trim($unit));
    $unit = preg_replace('/[Oo]hms?$/', 'Ohms', $unit);
    $unit = str_replace(['KOhms', 'KHz', 'Khz', 'Mhz', 'Ghz', 'KV', 'KA', 'KW'],
        ['kOhms', 'kHz', 'kHz', 'MHz', 'GHz', 'kV', 'kA', 'kW'], $unit);
    $bases = ['V' => 'voltage', 'A' => 'current', 'Ohms' => 'resistance', 'F' => 'capacitance',
        'H' => 'inductance', 'Hz' => 'frequency', 'W' => 'power', 'm' => 'length', 's' => 'time'];
    $prefixes = ['' => 1.0, 'p' => 1e-12, 'n' => 1e-9, 'u' => 1e-6, 'm' => 1e-3, 'k' => 1e3, 'M' => 1e6, 'G' => 1e9];
    if ($unit === 'cm') return ['length', .01];
    if ($unit === 'in') return ['length', .0254];
    if ($unit === 'ft') return ['length', .3048];
    if ($unit === 'min') return ['time', 60.0];
    if ($unit === 'h') return ['time', 3600.0];
    foreach ($bases as $base => $dimension) {
        foreach ($prefixes as $prefix => $factor) {
            if ($unit === $prefix . $base) return [$dimension, $factor];
        }
    }
    return ['literal:' . $unit, 1.0];
}

function searchFeatureUnits(array $feature): array
{
    $units = array_filter(array_map('trim', explode(',', (string) $feature['unit'])), 'strlen');
    if ($feature['data_type'] === 'range') {
        $metadata = json_decode((string) $feature['metadata'], true);
        foreach ($metadata['units'] ?? [] as $unit) if (is_string($unit) && trim($unit) !== '') $units[] = trim($unit);
    }
    return array_values(array_unique($units)) ?: [''];
}

function searchNumericValue($value): float
{
    if (!is_scalar($value) || is_bool($value) || !preg_match('/^[+-]?(?:\d+(?:\.\d*)?|\.\d+)(?:[eE][+-]?\d+)?$/D', trim((string) $value))) {
        throw new InvalidArgumentException('Enter a valid numeric value.');
    }
    $number = (float) $value;
    if (!is_finite($number) || abs($number) > 1e24 || ($number == 0 && preg_match('/[1-9]/', preg_replace('/[eE].*$/', '', (string) $value)))) {
        throw new InvalidArgumentException('Numeric value is outside the supported range.');
    }
    return $number;
}

function searchNumericBounds(array $feature, array $input): ?array
{
    $key = 'feature_' . $feature['id'];
    $mode = $input[$key . '_mode'] ?? 'exact';
    if (!in_array($mode, ['exact', 'range'], true)) throw new InvalidArgumentException('Invalid numeric search mode.');
    $units = searchFeatureUnits($feature);
    $bounds = [];
    foreach ($mode === 'range' ? ['min', 'max'] : ['exact'] as $side) {
        $value = $input[$key . ($side === 'exact' ? '' : '_' . $side)] ?? '';
        if ($value === '') { $bounds[$side] = null; continue; }
        $unit = $input[$key . ($side === 'exact' ? '_unit' : '_' . $side . '_unit')] ?? $units[0];
        if (!is_string($unit) || !in_array($unit, $units, true)) throw new InvalidArgumentException('Choose a unit defined for this feature.');
        [$dimension, $factor] = searchUnit($unit);
        $bounds[$side] = [searchNumericValue($value) * $factor, $dimension];
    }
    if ($mode === 'exact') $bounds = ['min' => $bounds['exact'], 'max' => $bounds['exact']];
    if (!$bounds['min'] && !$bounds['max']) return null;
    if ($bounds['min'] && $bounds['max']) {
        if ($bounds['min'][1] !== $bounds['max'][1]) throw new InvalidArgumentException('The range units are incompatible.');
        if ($bounds['min'][0] > $bounds['max'][0]) throw new InvalidArgumentException('Minimum must not exceed maximum.');
    }
    return $bounds;
}

function searchNumericMatches(array $feature, $raw, array $bounds): bool
{
    $data = json_decode((string) $raw, true);
    if (!is_array($data)) return false;
    $unit = $data['unit'] ?? '';
    if (!is_string($unit)) return false;
    [$dimension, $factor] = searchUnit($unit);
    $allowed = searchFeatureUnits($feature);
    $compatible = false;
    foreach ($allowed as $defined) if (searchUnit($defined)[0] === $dimension) $compatible = true;
    if (!$compatible) return false;
    $expectedDimension = ($bounds['min'] ?? $bounds['max'])[1];
    if ($dimension !== $expectedDimension) return false;
    try {
        $min = searchNumericValue($feature['data_type'] === 'range' ? ($data['min'] ?? null) : ($data['value'] ?? null)) * $factor;
        $max = searchNumericValue($feature['data_type'] === 'range' ? ($data['max'] ?? null) : ($data['value'] ?? null)) * $factor;
    } catch (InvalidArgumentException $e) { return false; }
    if ($min > $max) return false;
    $lowerTolerance = max(abs($max), abs($bounds['min'][0] ?? 0)) * 1e-12;
    $upperTolerance = max(abs($min), abs($bounds['max'][0] ?? 0)) * 1e-12;
    // A stored range matches when it overlaps the requested interval.
    return (!$bounds['min'] || $max + $lowerTolerance >= $bounds['min'][0])
        && (!$bounds['max'] || $min - $upperTolerance <= $bounds['max'][0]);
}
