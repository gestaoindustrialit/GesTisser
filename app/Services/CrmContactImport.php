<?php
declare(strict_types=1);

final class CrmContactImport
{
    const MAX_BYTES = 1048576;
    const MAX_CONTACTS = 1000;
    const LEGACY_HEADERS = ['nome', 'empresa', 'cargo', 'departamento', 'email', 'telefone', 'telemovel', 'notas'];

    const HEADERS = ['nome', 'empresa', 'cargo', 'departamento', 'email', 'telefone', 'telemovel', 'notas', 'setor', 'pais'];

    public static function read(string $path): array
    {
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

    private static function readRows($stream, string $delimiter, array $headers): array
    {
        $contacts = [];
        $record = 1;
        while (($row = fgetcsv($stream, 0, $delimiter)) !== false) {
            $record++;
            $row = array_map('trim', $row);
            if (!array_filter($row, function ($value) { return $value !== ''; })) {
                continue;
            }
            if (count($contacts) >= self::MAX_CONTACTS) {
                throw new InvalidArgumentException('Divida a lista em ficheiros de até 1 000 contactos.');
            }
            if (count($row) !== count($headers)) {
                throw new InvalidArgumentException("Registo $record — confirme o número de colunas.");
            }
            list($name, $company, $job, $department, $email, $phone, $mobile, $notes) = $row;
            if ($name === '' || ($email === '' && $phone === '' && $mobile === '')) {
                throw new InvalidArgumentException("Registo $record — indique o nome e um email, telefone ou telemóvel.");
            }
            if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                throw new InvalidArgumentException("Registo $record — corrija o endereço de email.");
            }
            foreach ([$phone, $mobile] as $number) {
                if ($number !== '' && !preg_match('/^\+?[0-9][0-9 .()\/-]*$/D', $number)) {
                    throw new InvalidArgumentException("Registo $record — corrija o número de telefone ou telemóvel.");
                }
            }
            $contacts[] = array_combine($headers, $row) + ['setor' => '', 'pais' => ''];
        }
        if (!$contacts) {
            throw new InvalidArgumentException('O ficheiro está vazio. Adicione pelo menos um contacto ao modelo.');
        }
        return $contacts;
    }
}
