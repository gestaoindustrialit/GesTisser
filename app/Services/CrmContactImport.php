<?php
declare(strict_types=1);

require_once __DIR__.'/CrmCommercialProfile.php';

final class CrmContactImport
{
    const MAX_BYTES = 1048576;
    const MAX_CONTACTS = 1000;
    const LEGACY_HEADERS = ['nome', 'empresa', 'cargo', 'departamento', 'email', 'telefone', 'telemovel', 'notas'];

    const HEADERS = ['nome', 'empresa', 'cargo', 'departamento', 'email', 'telefone', 'telemovel', 'notas', 'setor', 'pais'];

    const TEMPLATE_COLUMNS = [
        'Empresa no cartão' => 'empresa',
        'Nome' => 'nome',
        'Cargo no cartão' => 'cargo',
        'Telefone' => 'telefone',
        'Telemóvel' => 'telemovel',
        'Email' => 'email',
        'Morada do cartão' => 'morada',
        'País' => 'pais',
        'Observações' => 'notas',
    ];

    public static function template(string $view): array
    {
        $columns = self::TEMPLATE_COLUMNS + ['Departamento' => 'departamento'];
        if ($view === 'customers') {
            $columns = ['Empresa' => 'empresa', 'País' => 'pais'];
        } elseif ($view === 'leads') {
            $columns = [
                'Empresa' => 'empresa', 'Nome' => 'nome', 'Email' => 'email', 'Telefone' => 'telefone',
                'Telemóvel' => 'telemovel', 'País' => 'pais', 'NIF' => 'tax_number', 'Distrito' => 'district',
                'Origem' => 'source', 'Segmento' => 'segment', 'Potencial' => 'potential',
                'Prioridade' => 'priority', 'Valor estimado' => 'estimated_value', 'Probabilidade' => 'probability',
                'Decisão prevista' => 'expected_decision_date', 'Observações' => 'notas',
            ];
        }
        return $columns + array_flip(CrmCommercialProfile::FIELDS);
    }

    public static function sendCsv(string $filename, array $columns, array $records = [])
    {
        header('Content-Type: text/csv; charset=UTF-8');
        header('Content-Disposition: attachment; filename="'.$filename.'"');
        header('Cache-Control: no-store');
        $stream = fopen('php://output', 'wb');
        fwrite($stream, "\xEF\xBB\xBF");
        fputcsv($stream, array_keys($columns), ';');
        foreach ($records as $record) {
            $row = [];
            foreach ($columns as $key) {
                $value = (string)($record[$key] ?? '');
                // Prevent spreadsheet formula evaluation, including values starting with a tab or line break.
                $row[] = preg_match('/^(?:[\t\r\n]|[ \t]*[=+@-])/', $value) ? "'".$value : $value;
            }
            fputcsv($stream, $row, ';');
        }
        fclose($stream);
    }

    public static function read(string $path, string $extension = 'csv', string $view = 'contacts'): array
    {
        if ($extension === 'xlsx') {
            return self::readXlsx($path);
        }
        $contents = file_get_contents($path, false, null, 0, self::MAX_BYTES + 1);
        if ($contents === false || strlen($contents) > self::MAX_BYTES) {
            throw new InvalidArgumentException('Selecione um ficheiro CSV até 1 MB.');
        }
        if (substr($contents, 0, 3) === "\xEF\xBB\xBF") {
            $contents = substr($contents, 3);
        } elseif (preg_match('//u', $contents) !== 1 && function_exists('mb_convert_encoding')) {
            $contents = mb_convert_encoding($contents, 'UTF-8', 'Windows-1252');
        }
        if (strpos($contents, "\0") !== false || preg_match('//u', $contents) !== 1) {
            throw new InvalidArgumentException('Guarde o ficheiro em formato CSV UTF-8 e tente novamente.');
        }

        $stream = fopen('php://temp', 'w+b');
        try {
            fwrite($stream, $contents);
            foreach ([';', ',', "\t"] as $delimiter) {
                rewind($stream);
                $headers = array_map(function ($value) { return trim((string)$value); }, fgetcsv($stream, 0, $delimiter) ?: []);
                $template = self::template($view);
                $required = $view === 'contacts' ? array_keys(self::TEMPLATE_COLUMNS) : ['Empresa'];
                if (!array_diff($required, $headers) && !array_diff($headers, array_keys($template))
                    && count($headers) === count(array_unique($headers))) {
                    $fields = array_map(function ($header) use ($template) { return $template[$header]; }, $headers);
                    return self::readRows($stream, $delimiter, $fields, true, $view);
                }
                if ($view !== 'contacts') {
                    continue;
                }
                if ($headers === array_keys(self::TEMPLATE_COLUMNS)) {
                    return self::readRows($stream, $delimiter, array_values(self::TEMPLATE_COLUMNS), true);
                }
                $headers = array_map(function ($header) {
                    return strtolower(strtr($header, ['í' => 'i', 'Í' => 'I']));
                }, $headers);
                if ($headers === self::HEADERS || $headers === self::LEGACY_HEADERS) {
                    return self::readRows($stream, $delimiter, $headers);
                }
            }
        } finally {
            fclose($stream);
        }
        throw new InvalidArgumentException('Use o modelo de contactos e mantenha os cabeçalhos e a ordem das colunas.');
    }

    private static function readXlsx(string $path): array
    {
        if (!class_exists('ZipArchive') || !function_exists('simplexml_load_string')) {
            throw new InvalidArgumentException('O servidor não consegue ler Excel. Guarde a folha Contactos em CSV.');
        }
        $size = filesize($path);
        $zip = new ZipArchive();
        if ($size === false || $size > self::MAX_BYTES || $zip->open($path) !== true) {
            throw new InvalidArgumentException('Selecione um ficheiro Excel (.xlsx) válido até 1 MB.');
        }
        try {
            $expandedSize = 0;
            for ($index = 0; $index < $zip->numFiles; $index++) {
                $entry = $zip->statIndex($index);
                if ($entry === false) {
                    throw new InvalidArgumentException('Não foi possível ler o ficheiro Excel.');
                }
                $expandedSize += $entry['size'];
                if ($expandedSize > 24 * 1024 * 1024) {
                    throw new InvalidArgumentException('O ficheiro Excel é demasiado grande depois de descomprimido.');
                }
            }
        } finally {
            $zip->close();
        }

        require_once __DIR__.'/ArticleSpreadsheet.php';
        $columns = array_combine(
            ['empresa_no_cartao', 'nome', 'cargo_no_cartao', 'telefone', 'telemovel', 'email', 'morada_do_cartao', 'pais', 'observacoes'],
            array_values(self::TEMPLATE_COLUMNS)
        );
        try {
            $rows = ArticleSpreadsheet::readWithColumns($path, 'xlsx', $columns, array_keys($columns));
        } catch (RuntimeException $exception) {
            throw new InvalidArgumentException('O Excel deve incluir uma folha com os cabeçalhos do modelo de contactos.', 0, $exception);
        }

        $contacts = [];
        foreach ($rows as $index => $row) {
            $contact = [];
            foreach ($columns as $header => $field) {
                $contact[$field] = trim((string)($row[$header] ?? ''));
            }
            self::addContact($contacts, $contact, $index + 2, true);
        }
        return self::requireContacts($contacts);
    }

    private static function readRows($stream, string $delimiter, array $headers, bool $isProspecting = false, string $view = 'contacts'): array
    {
        $contacts = [];
        $record = 1;
        while (($row = fgetcsv($stream, 0, $delimiter)) !== false) {
            $record++;
            $row = array_map('trim', $row);
            if (!array_filter($row, function ($value) { return $value !== ''; })) {
                continue;
            }
            if (count($row) !== count($headers)) {
                throw new InvalidArgumentException("Registo $record — confirme o número de colunas.");
            }
            $contact = array_combine($headers, $row);
            foreach ($contact as &$value) {
                if (preg_match("/^'(?:[\t\r\n]|[ \t]*[=+@-])/", $value)) {
                    $value = substr($value, 1);
                }
            }
            unset($value);
            try {
                $contact = CrmCommercialProfile::values($contact) + $contact;
            } catch (InvalidArgumentException $exception) {
                throw new InvalidArgumentException("Registo $record — ".$exception->getMessage(), 0, $exception);
            }
            if ($view !== 'contacts' && ($contact['empresa'] ?? '') === '') {
                throw new InvalidArgumentException("Registo $record — indique a empresa.");
            }
            $contact += ['empresa'=>'', 'nome'=>'', 'cargo'=>'', 'email'=>'', 'telefone'=>'', 'telemovel'=>'', 'notas'=>''];
            self::addContact($contacts, $contact, $record, $isProspecting);
        }
        return self::requireContacts($contacts);
    }

    private static function addContact(array &$contacts, array $contact, int $record, bool $isProspecting)
    {
        if (count($contacts) >= self::MAX_CONTACTS) {
            throw new InvalidArgumentException('Divida a lista em ficheiros de até 1 000 contactos.');
        }
        $contact += ['departamento' => '', 'setor' => '', 'pais' => '', 'morada' => ''];
        $hasChannel = $contact['email'] !== '' || $contact['telefone'] !== '' || $contact['telemovel'] !== '';
        if ($isProspecting) {
            if ($contact['nome'] === '' && $contact['empresa'] === '' && !$hasChannel) {
                throw new InvalidArgumentException("Registo $record — indique o nome, a empresa, um email, telefone ou telemóvel.");
            }
        } elseif ($contact['nome'] === '' || !$hasChannel) {
            throw new InvalidArgumentException("Registo $record — indique o nome e um email, telefone ou telemóvel.");
        }
        if ($contact['email'] !== '' && !filter_var($contact['email'], FILTER_VALIDATE_EMAIL)) {
            throw new InvalidArgumentException("Registo $record — corrija o endereço de email.");
        }
        foreach ([$contact['telefone'], $contact['telemovel']] as $number) {
            if ($number !== '' && !preg_match('/^\+?[0-9][0-9 .()\/-]*$/D', $number)) {
                throw new InvalidArgumentException("Registo $record — corrija o número de telefone ou telemóvel.");
            }
        }
        $contacts[] = $contact;
    }

    private static function requireContacts(array $contacts): array
    {
        if (!$contacts) {
            throw new InvalidArgumentException('O ficheiro está vazio. Adicione pelo menos um contacto ao modelo.');
        }
        return $contacts;
    }
}
