<?php
declare(strict_types=1);

final class CrmCommercialProfile
{
    const FIELDS = [
        'sector' => 'Setor de atividade',
        'locality' => 'Localidade / Província',
        'website' => 'Website',
        'turnover_meur' => 'Volume de negócios (M€)',
        'commercial_owner' => 'Responsável comercial',
        'interest_sr' => 'SR',
        'interest_bb' => 'BB',
        'interest_bopp' => 'BOPP',
        'commercial_zone' => 'Zona comercial',
        'commercial_zone_description' => 'Descrição da zona comercial',
        'last_visit_date' => 'Data da última visita',
    ];

    const INTEREST = ['interest_sr', 'interest_bb', 'interest_bopp'];
    const STATES = ['Sim', 'Não', 'Desconhecido'];

    public static function identity(string $value): string
    {
        $value = trim(preg_replace('/\s+/u', ' ', $value) ?? $value);
        return function_exists('mb_strtolower') ? mb_strtolower($value, 'UTF-8') : strtolower($value);
    }

    public static function erpCompanyIds(PDO $pdo): array
    {
        $ids = [];
        foreach ($pdo->query('SELECT id, name, country FROM erp_customers')->fetchAll(PDO::FETCH_ASSOC) as $customer) {
            $name = self::identity($customer['name']);
            $country = self::identity((string)$customer['country']);
            $ids[$name][$country] = isset($ids[$name][$country]) ? 0 : (int)$customer['id'];
        }
        return $ids;
    }

    public static function values(array $input): array
    {
        $values = [];
        foreach (self::FIELDS as $key => $label) {
            if (!array_key_exists($key, $input)) {
                continue;
            }
            if ($input[$key] !== null && !is_scalar($input[$key])) {
                throw new InvalidArgumentException("$label inválido.");
            }
            $value = trim((string)$input[$key]);
            if (in_array($key, self::INTEREST, true) && $value !== '') {
                $states = ['sim' => 'Sim', 'não' => 'Não', 'nao' => 'Não', 'desconhecido' => 'Desconhecido'];
                $value = $states[self::identity($value)] ?? null;
                if ($value === null) {
                    throw new InvalidArgumentException("$label deve ser Sim, Não ou Desconhecido.");
                }
            }
            if ($key === 'turnover_meur' && $value !== '') {
                $value = str_replace(',', '.', $value);
                if (!preg_match('/^\d+(?:\.\d+)?$/D', $value) || !is_finite((float)$value)) {
                    throw new InvalidArgumentException('Indique um volume de negócios válido em milhões de euros.');
                }
            }
            if ($key === 'website' && $value !== '') {
                $site = strpos($value, '://') === false ? 'https://'.$value : $value;
                if (!preg_match('#^https?://#i', $site) || !filter_var($site, FILTER_VALIDATE_URL)) {
                    throw new InvalidArgumentException('Indique um website válido.');
                }
            }
            if ($key === 'last_visit_date' && $value !== '') {
                $format = strpos($value, '/') === false ? 'Y-m-d' : 'd/m/Y';
                $date = DateTimeImmutable::createFromFormat('!'.$format, $value);
                if (!$date || $date->format($format) !== $value || (int)$date->format('Y') < 1) {
                    throw new InvalidArgumentException('Indique a data da última visita no formato AAAA-MM-DD ou DD/MM/AAAA.');
                }
                $value = $date->format('Y-m-d');
            }
            $values[$key] = $value === '' ? null : $value;
        }
        return $values;
    }

    public static function filters(array $input, array $expressions, array &$parameters): string
    {
        $conditions = [];
        foreach ($expressions as $field => $sql) {
            $value = trim(is_string($input[$field] ?? null) ? $input[$field] : '');
            if ($value === '') {
                continue;
            }
            if (in_array($field, self::INTEREST, true)) {
                $conditions[] = "COALESCE($sql, 'Desconhecido') = ?";
            } elseif ($field === 'last_visit_date') {
                $conditions[] = "$sql >= ?";
            } elseif ($field === 'turnover_meur') {
                if (!is_numeric(str_replace(',', '.', $value))) {
                    continue;
                }
                $conditions[] = "$sql >= CAST(? AS REAL)";
                $value = str_replace(',', '.', $value);
            } else {
                $conditions[] = "instr(lower($sql), lower(?)) > 0";
            }
            $parameters[] = $value;
        }
        return $conditions ? ' AND '.implode(' AND ', $conditions) : '';
    }
}
