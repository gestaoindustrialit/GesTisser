<?php
declare(strict_types=1);

final class CustomerSpreadsheet
{
    public static function columns(): array
    {
        return [
            'codigo'=>'code', 'nome'=>'name', 'nif'=>'tax_number', 'pais'=>'country',
            'codigo_cliente'=>'code', 'cod_cliente'=>'code', 'cliente'=>'name',
            'nome_cliente'=>'name', 'nome_fiscal'=>'name', 'razao_social'=>'name',
            'prefixo_pais'=>'country_prefix', 'telefone'=>'phone', 'telemovel'=>'mobile',
            'email'=>'email', 'morada_1'=>'address', 'morada_2'=>'address_2', 'cidade'=>'city',
            'codigo_postal'=>'postal_code', 'fax'=>'fax', 'contacto'=>'contact_name',
            'vendedor'=>'salesperson', 'desconto_percentagem'=>'discount_percent',
            'observacoes'=>'notes', 'saldo'=>'balance', 'plafond'=>'credit_limit', 'ativo'=>'is_active'
        ];
    }

    public static function read(string $path, string $extension): array
    {
        require_once __DIR__.'/ArticleSpreadsheet.php';
        return ArticleSpreadsheet::readWithColumns(
            $path,
            $extension,
            self::columns(),
            ['codigo', 'nome']
        );
    }

    /** Headers shown in the downloadable model, excluding import-only aliases. */
    public static function templateColumns(): array
    {
        $headers=[];$targets=[];
        foreach (self::columns() as $header=>$target) {
            if (isset($targets[$target])) { continue; }
            $targets[$target]=true;$headers[]=$header;
        }
        return $headers;
    }

    public static function importUpload(PDO $pdo, int $userId, array $file): int
    {
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'] ?? '')) {
            throw new RuntimeException('Selecione um ficheiro Excel ou CSV válido.');
        }
        $extension = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
        if (!in_array($extension, ['xlsx', 'csv'], true)) {
            throw new RuntimeException('Formato inválido. Utilize .xlsx ou .csv.');
        }
        $rows = self::read($file['tmp_name'], $extension);
        $mapping = self::columns();
        foreach ($rows as $index => $row) {
            $values = [];
            foreach ($row as $header => $raw) {
                $column = $mapping[$header];
                $value = trim((string)$raw);
                if (in_array($column, ['discount_percent', 'balance', 'credit_limit'], true)) {
                    $value = (float)str_replace(',', '.', $value);
                }
                if ($column === 'is_active') {
                    $value = in_array(strtolower($value), ['1', 'sim', 'yes', 'ativo'], true) ? 1 : 0;
                }
                $values[$column] = $value;
            }
            if ($values['code'] === '' || $values['name'] === '') {
                throw new RuntimeException(sprintf('O registo %d deve ter código e nome.', $index + 1));
            }
            $columns = array_keys($values);
            $updates = ['updated_at=CURRENT_TIMESTAMP'];
            foreach ($columns as $column) {
                if ($column !== 'code') {
                    $updates[] = $column . '=excluded.' . $column;
                }
            }
            $pdo->prepare('INSERT INTO erp_customers(' . implode(',', $columns) . ') VALUES ('
                . implode(',', array_fill(0, count($columns), '?')) . ') ON CONFLICT(code) DO UPDATE SET '
                . implode(',', $updates))->execute(array_values($values));
        }
        $count = count($rows);
        gt_erp_audit($pdo, $userId, 'bulk_import', 'erp_customers', null, [], ['rows'=>$count, 'format'=>$extension]);
        return $count;
    }

    public static function export(PDO $pdo)
    {
        $headers = self::templateColumns();
        $mapping = self::columns();
        $columns = array_map(function ($header) use ($mapping) {
            return $mapping[$header];
        }, $headers);
        $customers = $pdo->query('SELECT ' . implode(',', $columns) . ' FROM erp_customers ORDER BY code COLLATE NOCASE, id');
        self::downloadXlsx($headers, $customers->fetchAll(PDO::FETCH_NUM), 'clientes_' . date('Y-m-d') . '.xlsx');
    }

    public static function downloadXlsx(array $headers, array $rows, string $filename)
    {
        array_unshift($rows, $headers);
        $sheetRows = '';
        foreach ($rows as $row) {
            $sheetRows .= '<row>';
            foreach ($row as $value) {
                $sheetRows .= '<c t="inlineStr"><is><t xml:space="preserve">'
                    . htmlspecialchars((string)$value, ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE | ENT_DISALLOWED, 'UTF-8')
                    . '</t></is></c>';
            }
            $sheetRows .= '</row>';
        }
        $files=[
        '[Content_Types].xml'=>'<?xml version="1.0"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/></Types>',
        '_rels/.rels'=>'<?xml version="1.0"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>',
        'xl/workbook.xml'=>'<?xml version="1.0"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="Clientes" sheetId="1" r:id="rId1"/></sheets></workbook>',
        'xl/_rels/workbook.xml.rels'=>'<?xml version="1.0"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/></Relationships>',
        'xl/worksheets/sheet1.xml'=>'<?xml version="1.0"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>'.$sheetRows.'</sheetData></worksheet>'
        ];

        $tmp = tempnam(sys_get_temp_dir(), 'customers_');
        if ($tmp === false) {
            throw new RuntimeException('Não foi possível preparar o ficheiro Excel.');
        }
        try {
            $zip = new ZipArchive();
            if ($zip->open($tmp, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
                throw new RuntimeException('Não foi possível criar o ficheiro Excel.');
            }
            $written = true;
            foreach ($files as $name => $body) {
                $written = $zip->addFromString($name, $body) && $written;
            }
            if (!$zip->close() || !$written) {
                throw new RuntimeException('Não foi possível guardar o ficheiro Excel.');
            }
            header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
            header('Content-Disposition: attachment; filename="' . $filename . '"');
            header('Content-Length: ' . filesize($tmp));
            readfile($tmp);
        } finally {
            unlink($tmp);
        }
    }
}
