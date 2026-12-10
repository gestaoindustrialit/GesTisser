<?php
declare(strict_types=1);

require_once __DIR__.'/CrmCommercialProfile.php';

class CrmService
{
    const ACTIVITY_TYPES = [
        'CALL' => 'Chamada', 'EMAIL' => 'Email', 'MEETING' => 'Reunião',
        'TASK' => 'Tarefa', 'FOLLOW_UP' => 'Seguimento', 'QUOTE' => 'Proposta',
        'NOTE' => 'Nota', 'OTHER' => 'Outra',
    ];

    private $pdo;
    private $user;
    private $erpCompanyIds;
    public function __construct(PDO $pdo, array $user) { $this->pdo=$pdo; $this->user=$user; }
    public function canView(): bool { return (int)($this->user['is_admin']??0)===1 || gt_erp_user_can($this->pdo,$this->user,'crm.view'); }
    public function isAdmin(): bool { return (int)($this->user['is_admin']??0)===1 || gt_erp_user_can($this->pdo,$this->user,'crm.admin'); }
    public function visibilitySql(string $alias='l'): array {
        if ($this->isAdmin()) return ['1=1',[]];
        return ['('.$alias.'.visibility="shared" OR '.$alias.'.created_by=? OR '.$alias.'.assigned_to=?)',[(int)$this->user['id'],(int)$this->user['id']]];
    }
    public function leads(array $filters = [], int $id = 0): array
    {
        list($where, $parameters) = $this->visibilitySql();
        if ($id) {
            $where .= ' AND l.id = ?';
            $parameters[] = $id;
        }
        $where .= CrmCommercialProfile::filters($filters, $this->profileExpressions('l') + [
            'q' => "l.company || ' ' || COALESCE(l.contact_name, '') || ' ' || COALESCE(l.email, '')",
            'country' => 'l.country',
        ], $parameters);
        $stmt = $this->pdo->prepare('SELECT l.*, u.name assigned_name FROM crm_leads l
            LEFT JOIN users u ON u.id = l.assigned_to WHERE '.$where.' ORDER BY l.updated_at DESC, l.id DESC');
        $stmt->execute($parameters);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    private function profileExpressions(string $alias): array
    {
        $fields = array_keys(CrmCommercialProfile::FIELDS);
        return array_combine($fields, array_map(function ($field) use ($alias) { return "$alias.$field"; }, $fields));
    }

    public function companies(array $filters = [], int $id = 0): array
    {
        $parameters = [];
        $where = '1=1';
        if ($id) {
            $where .= ' AND co.id = ?';
            $parameters[] = $id;
        }
        $where .= CrmCommercialProfile::filters($filters, $this->profileExpressions('co') + [
            'q' => 'co.name', 'country' => 'co.country',
        ], $parameters);
        $stmt = $this->pdo->prepare('SELECT co.* FROM crm_companies co WHERE '.$where.' ORDER BY co.name COLLATE NOCASE, co.id');
        $stmt->execute($parameters);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function saveCompany(array $input, int $id = 0): int
    {
        $this->requireManage();
        $name = trim((string)($input['name'] ?? ''));
        if ($name === '') {
            throw new InvalidArgumentException('Indique o nome da empresa.');
        }
        $country = trim((string)($input['country'] ?? ''));
        $values = CrmCommercialProfile::values($input) + [
            'name' => $name, 'country' => $country,
            'name_key' => CrmCommercialProfile::identity($name), 'country_key' => CrmCommercialProfile::identity($country),
        ];
        $erpId = (int)($input['erp_customer_id'] ?? 0);
        if ($erpId) {
            $lookup = $this->pdo->prepare('SELECT id FROM erp_customers WHERE id = ?');
            $lookup->execute([$erpId]);
            if (!$lookup->fetchColumn()) {
                throw new InvalidArgumentException('Cliente ERP inválido.');
            }
            $values['erp_customer_id'] = $erpId;
        }
        $this->pdo->exec('BEGIN IMMEDIATE');
        try {
            if ($id) {
                if (!$this->companies([], $id)) {
                    throw new InvalidArgumentException('Empresa indisponível.');
                }
                $this->updateRecord('crm_companies', $id, $values);
            } else {
                $id = $this->findOrCreateCompany($name, $country, CrmCommercialProfile::values($input), $erpId);
            }
            $this->pdo->exec('COMMIT');
            return $id;
        } catch (Throwable $exception) {
            $this->pdo->exec('ROLLBACK');
            if ($exception instanceof PDOException && (int)($exception->errorInfo[1] ?? 0) === 19) {
                throw new InvalidArgumentException('Já existe uma ficha para esta empresa e país.');
            }
            throw $exception;
        }
    }

    public function erpCompaniesWithoutProfile(array $filters): array
    {
        $parameters = [];
        $expressions = array_fill_keys(array_keys(CrmCommercialProfile::FIELDS), 'NULL');
        $expressions['locality'] = 'customer.city';
        $where = CrmCommercialProfile::filters($filters, $expressions + ['q'=>'customer.name', 'country'=>'customer.country'], $parameters);
        $stmt = $this->pdo->prepare('SELECT customer.* FROM erp_customers customer
            WHERE NOT EXISTS (SELECT 1 FROM crm_companies co WHERE co.erp_customer_id = customer.id)'.$where.' ORDER BY customer.name COLLATE NOCASE');
        $stmt->execute($parameters);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    private function matchingErpCompany(string $nameKey, string $countryKey): int
    {
        if ($this->erpCompanyIds === null) {
            $this->erpCompanyIds = CrmCommercialProfile::erpCompanyIds($this->pdo);
        }
        return $this->erpCompanyIds[$nameKey][$countryKey] ?? 0;
    }

    private function findOrCreateCompany(string $name, string $country, array $profile, int $erpId = 0): int
    {
        $nameKey = CrmCommercialProfile::identity($name);
        $countryKey = CrmCommercialProfile::identity($country);
        $find = $this->pdo->prepare('SELECT id, country_key FROM crm_companies WHERE name_key = ? ORDER BY id');
        $find->execute([$nameKey]);
        $matches = $find->fetchAll(PDO::FETCH_KEY_PAIR);
        $exact = array_search($countryKey, $matches, true);
        $id = $exact === false ? 0 : (int)$exact;
        $profile = array_filter($profile, function ($value) { return $value !== null; });
        if (!$id && count($matches) === 1 && ($countryKey === '' || reset($matches) === '')) {
            $id = (int)key($matches);
            if ($countryKey !== '') {
                $profile += ['country'=>$country, 'country_key'=>$countryKey];
            }
        }
        $erpId = $erpId ?: $this->matchingErpCompany($nameKey, $countryKey);
        if ($erpId) {
            $linked = $this->pdo->prepare('SELECT id FROM crm_companies WHERE erp_customer_id = ?');
            $linked->execute([$erpId]);
            $linkedId = (int)$linked->fetchColumn();
            $linked->closeCursor();
            if ($linkedId && $id && $linkedId !== $id) {
                throw new InvalidArgumentException('Já existe outra ficha CRM associada ao cliente ERP.');
            }
            $id = $id ?: $linkedId;
            $profile['erp_customer_id'] = $erpId;
        }
        if (!$id) {
            return $this->insertRecord('crm_companies', [
                'name'=>$name, 'country'=>$country, 'name_key'=>$nameKey, 'country_key'=>$countryKey,
            ] + $profile);
        }
        $this->updateRecord('crm_companies', $id, $profile);
        return $id;
    }

    private function requireManage()
    {
        if (!$this->canManage()) {
            throw new InvalidArgumentException('Não tem permissão para gerir o CRM.');
        }
    }

    private function updateRecord(string $table, int $id, array $values)
    {
        if (!$values) {
            return;
        }
        $assignments = implode(' = ?, ', array_keys($values)).' = ?';
        $stmt = $this->pdo->prepare("UPDATE $table SET $assignments, updated_at = CURRENT_TIMESTAMP WHERE id = ?");
        $stmt->execute(array_merge(array_values($values), [$id]));
    }

    public function canManage(): bool
    {
        return $this->canView() && ($this->isAdmin() || gt_erp_user_can($this->pdo, $this->user, 'crm.manage'));
    }

    public function contacts(string $search, int $page, string $sector = '', string $country = '', array $filters = [], int $id = 0, int $companyId = 0): array
    {
        list($select, $from, $parameters) = $this->contactQuery(
            ['q'=>$search, 'sector'=>$sector, 'country'=>$country] + $filters, $id, $companyId
        );
        $limit = $page > 0 ? ' LIMIT 26 OFFSET '.(($page - 1) * 25) : '';
        $query = $this->pdo->prepare("SELECT $select $from ORDER BY c.id DESC".$limit);
        $query->execute($parameters);
        return $query->fetchAll(PDO::FETCH_ASSOC);
    }

    public function contactPage(array $filters, int $page): array
    {
        $size = 24;
        list($select, $from, $parameters) = $this->contactQuery($filters);
        $count = $this->pdo->prepare("SELECT COUNT(*) $from");
        $count->execute($parameters);
        $total = (int)$count->fetchColumn();
        $count->closeCursor();
        $pages = max(1, (int)ceil($total / $size));
        $page = max(1, min($page, $pages));
        $offset = ($page - 1) * $size;
        $query = $this->pdo->prepare("SELECT $select $from ORDER BY c.id DESC LIMIT $size OFFSET $offset");
        $query->execute($parameters);
        $rows = $query->fetchAll(PDO::FETCH_ASSOC);
        return [
            'contacts'=>$rows, 'total'=>$total, 'page'=>$page, 'pages'=>$pages,
            'first'=>$rows ? $offset + 1 : 0, 'last'=>$offset + count($rows),
        ];
    }

    private function contactQuery(array $filters, int $id = 0, int $companyId = 0): array
    {
        list($visibility, $parameters) = $this->visibilitySql();
        $companyName = "COALESCE(co.name, NULLIF(trim(c.company), ''), customer.name, l.company)";
        $countrySql = "COALESCE(NULLIF(trim(co.country), ''), NULLIF(trim(c.country), ''), NULLIF(trim(l.country), ''), trim(customer.country))";
        $expressions = [];
        foreach (array_keys(CrmCommercialProfile::FIELDS) as $field) {
            $expressions[$field] = "COALESCE(co.$field, l.$field)";
        }
        $expressions['sector'] = "COALESCE(co.sector, c.sector, l.sector)";
        $expressions += ['q' => "c.name || ' ' || COALESCE($companyName, '') || ' ' || COALESCE(c.email, '')", 'country' => $countrySql];
        $where = CrmCommercialProfile::filters($filters, $expressions, $parameters);
        if ($id) {
            $where .= ' AND c.id = ?';
            $parameters[] = $id;
        }
        if ($companyId) {
            $where .= ' AND co.id = ?';
            $parameters[] = $companyId;
        }
        $select = $expressions['sector'].' AS profile_sector';
        foreach (array_keys(CrmCommercialProfile::FIELDS) as $field) {
            if ($field !== 'sector') {
                $select .= ', '.$expressions[$field].' AS '.$field;
            }
        }
        $columns = "c.*, $companyName AS company_name, $countrySql AS company_country, co.id AS linked_company_id, $select";
        $from = "FROM crm_contacts c
             LEFT JOIN crm_leads l ON l.id = c.lead_id
             LEFT JOIN erp_customers customer ON customer.id = c.customer_id
             LEFT JOIN crm_companies co ON co.id = COALESCE(c.company_id, l.company_id) OR
                 (c.company_id IS NULL AND l.company_id IS NULL AND co.erp_customer_id = c.customer_id)
             WHERE (c.lead_id IS NULL OR $visibility) $where";
        return [$columns, $from, $parameters];
    }

    public function saveContact(array $input, int $id = 0): int
    {
        $this->requireManage();
        if ($id && !$this->contacts('', 0, '', '', [], $id)) {
            throw new InvalidArgumentException('Contacto indisponível.');
        }
        $values = [];
        foreach (['name','job_title','department','email','phone','mobile','notes','card_address','country'] as $field) {
            $values[$field] = trim((string)($input[$field] ?? ''));
        }
        $companyId = (int)($input['company_id'] ?? 0);
        if ($companyId) {
            $company = $this->companies([], $companyId)[0] ?? null;
            if (!$company) {
                throw new InvalidArgumentException('Empresa indisponível.');
            }
            $values['company'] = $company['name'];
        }
        if (!$companyId && $values['name'] === '' && $values['email'] === '' && $values['phone'] === '' && $values['mobile'] === '') {
            throw new InvalidArgumentException('Indique um nome, empresa, email, telefone ou telemóvel.');
        }
        if ($values['email'] !== '' && !filter_var($values['email'], FILTER_VALIDATE_EMAIL)) {
            throw new InvalidArgumentException('Indique um endereço de email válido.');
        }
        $values['company_id'] = $companyId ?: null;
        if ($id) {
            $existing = $this->contacts('', 0, '', '', [], $id)[0] ?? null;
            if (!empty($existing['lead_id'])) {
                $lead = $this->leads([], (int)$existing['lead_id'])[0] ?? null;
                if (!$lead || !$this->canEditLead($lead)) {
                    throw new InvalidArgumentException('Não tem permissão para editar este contacto.');
                }
            }
            if (!$existing) {
                throw new InvalidArgumentException('Contacto indisponível.');
            }
            $this->updateRecord('crm_contacts', $id, $values);
            return $id;
        }
        return $this->insertRecord('crm_contacts', $values + ['created_by'=>(int)$this->user['id']]);
    }

    private function insertRecord(string $table, array $values): int
    {
        $columns = implode(',', array_keys($values));
        $parameters = implode(',', array_fill(0, count($values), '?'));
        $stmt = $this->pdo->prepare("INSERT INTO $table ($columns) VALUES ($parameters)");
        $stmt->execute(array_values($values));
        return (int)$this->pdo->lastInsertId();
    }

    public function importContacts(array $contacts): array
    {
        if (!$this->canManage()) {
            throw new InvalidArgumentException('Não tem permissão para importar contactos.');
        }
        $insert = $this->pdo->prepare(
            'INSERT INTO crm_contacts (name, company, job_title, department, email, phone, mobile, notes, sector, country, card_address, company_id, created_by)
             SELECT :name, :company, :job, :department, :email, :phone, :mobile, :notes, :sector, :country, :address, :company_id, :user
             WHERE NOT EXISTS (
                 SELECT 1 FROM crm_contacts
                 WHERE lead_id IS NULL AND customer_id IS NULL
                   AND (company_id IS NULL OR company_id = :company_id OR :company_id IS NULL)
                   AND (company_id = :company_id OR :country = \'\' OR COALESCE(trim(country), \'\') = :country COLLATE NOCASE)
                   AND ((:email <> \'\' AND lower(trim(email)) = lower(:email))
                    OR (:email = \'\' AND COALESCE(email, \'\') = \'\'
                        AND name = :name COLLATE NOCASE AND (company_id = :company_id OR COALESCE(company, \'\') = :company COLLATE NOCASE)
                        AND COALESCE(phone, \'\') = :phone AND COALESCE(mobile, \'\') = :mobile))
             )'
        );
        $imported = 0;
        $this->pdo->exec('BEGIN IMMEDIATE');
        try {
            foreach ($contacts as $contact) {
                $profile = CrmCommercialProfile::values($contact + ['sector' => $contact['setor'] ?? '']);
                $companyId = $contact['empresa'] === '' ? null : $this->findOrCreateCompany(
                    $contact['empresa'], $contact['pais'] ?? '', $profile
                );
                $insert->execute([
                    'name' => $contact['nome'],
                    'company' => $contact['empresa'],
                    'job' => $contact['cargo'],
                    'department' => $contact['departamento'] ?? '',
                    'email' => $contact['email'],
                    'phone' => $contact['telefone'],
                    'mobile' => $contact['telemovel'],
                    'notes' => $contact['notas'],
                    'sector' => $contact['setor'] ?? '',
                    'country' => $contact['pais'] ?? '',
                    'address' => $contact['morada'] ?? '',
                    'company_id' => $companyId,
                    'user' => (int)$this->user['id'],
                ]);
                $imported += $insert->rowCount();
            }
            $this->pdo->exec('COMMIT');
        } catch (Throwable $e) {
            $this->pdo->exec('ROLLBACK');
            throw $e;
        }
        return ['imported' => $imported, 'duplicates' => count($contacts) - $imported];
    }

    public function importCommercialRecords(string $view, array $records): array
    {
        if ($view === 'contacts') {
            return $this->importContacts($records);
        }
        $this->requireManage();
        $count = 0;
        $duplicates = 0;
        $this->pdo->exec('BEGIN IMMEDIATE');
        try {
            if ($view === 'leads') {
                $companyLookup = $this->pdo->prepare('SELECT id FROM crm_companies WHERE name_key = ? AND country_key = ?');
                $lookup = $this->pdo->prepare("SELECT id FROM crm_leads WHERE created_by = ?
                    AND lower(trim(company)) = lower(trim(?)) AND lower(COALESCE(trim(country), '')) = lower(trim(?))
                    AND lower(COALESCE(trim(email), '')) = lower(trim(?))
                    AND (? <> '' OR lower(COALESCE(trim(contact_name), '')) = lower(trim(?))) LIMIT 1");
            }
            foreach ($records as $record) {
                if ($view === 'customers') {
                    $this->findOrCreateCompany($record['empresa'], $record['pais'] ?? '', CrmCommercialProfile::values($record));
                } else {
                    $lookup->execute([(int)$this->user['id'], $record['empresa'], $record['pais'] ?? '',
                        $record['email'], $record['email'], $record['nome']]);
                    $existing = $lookup->fetchColumn();
                    $lookup->closeCursor();
                    if ($existing) {
                        $profile = array_filter(CrmCommercialProfile::values($record), function ($value) { return $value !== null; });
                        $this->updateRecord('crm_leads', (int)$existing, $profile);
                        $duplicates++;
                        continue;
                    }
                    $companyLookup->execute([CrmCommercialProfile::identity($record['empresa']),
                        CrmCommercialProfile::identity($record['pais'] ?? '')]);
                    $companyId = (int)$companyLookup->fetchColumn();
                    $companyLookup->closeCursor();
                    $this->saveLead($record + [
                        'company' => $record['empresa'], 'contact_name' => $record['nome'], 'company_id' => $companyId,
                        'phone' => $record['telefone'], 'mobile' => $record['telemovel'], 'country' => $record['pais'] ?? '',
                        'notes' => $record['notas'],
                    ]);
                }
                $count++;
            }
            $this->pdo->exec('COMMIT');
        } catch (Throwable $exception) {
            $this->pdo->exec('ROLLBACK');
            throw $exception;
        }
        return ['imported' => $count, 'duplicates' => $duplicates];
    }

    public function commercialExport(string $view, array $filters): array
    {
        if ($view === 'customers') {
            $companies = $this->companies($filters);
            foreach ($this->erpCompaniesWithoutProfile($filters) as $customer) {
                $companies[] = ['name'=>$customer['name'], 'country'=>$customer['country'], 'locality'=>$customer['city']];
            }
            return array_map(function ($row) {
                return ['empresa'=>$row['name'], 'pais'=>$row['country']] + $row;
            }, $companies);
        }
        if ($view === 'leads') {
            return array_map(function ($row) {
                return [
                    'empresa'=>$row['company'], 'nome'=>$row['contact_name'], 'telefone'=>$row['phone'],
                    'telemovel'=>$row['mobile'], 'pais'=>$row['country'], 'notas'=>$row['notes'],
                ] + $row;
            }, $this->leads($filters));
        }
        return array_map(function ($row) {
            return [
                'empresa'=>$row['company_name'], 'nome'=>$row['name'], 'cargo'=>$row['job_title'],
                'telefone'=>$row['phone'], 'telemovel'=>$row['mobile'], 'morada'=>$row['card_address'],
                'pais'=>$row['company_country'], 'notas'=>$row['notes'], 'departamento'=>$row['department'],
                'sector'=>$row['profile_sector'],
            ] + $row;
        }, $this->contacts($filters['q'] ?? '', 0, $filters['sector'] ?? '', $filters['country'] ?? '', $filters));
    }

    public function opportunityReport(): array
    {
        return $this->pdo->query('SELECT stage, COUNT(*) total, SUM(estimated_value) value,
                                        SUM(estimated_value * probability / 100.0) weighted
                                   FROM crm_opportunities GROUP BY stage')->fetchAll(PDO::FETCH_UNIQUE | PDO::FETCH_ASSOC);
    }

    public function leadVisibility(): string
    {
        $stmt = $this->pdo->prepare('SELECT leads_visibility FROM crm_user_settings WHERE user_id=?');
        $stmt->execute([(int)$this->user['id']]);
        return (string)($stmt->fetchColumn() ?: 'private');
    }

    public function saveLeadVisibility(string $visibility)
    {
        if (!in_array($visibility, ['private', 'shared'], true)) {
            throw new RuntimeException('Escolha uma visibilidade válida.');
        }
        $uid = (int)$this->user['id'];
        $this->pdo->beginTransaction();
        try {
            $this->pdo->prepare('INSERT OR IGNORE INTO crm_user_settings(user_id) VALUES (?)')->execute([$uid]);
            $this->pdo->prepare('UPDATE crm_user_settings SET leads_visibility=?, updated_at=CURRENT_TIMESTAMP WHERE user_id=?')->execute([$visibility, $uid]);
            $this->pdo->commit();
        } catch (Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
    }

    public function staleDays(): int
    {
        return (int)$this->pdo->query("SELECT value FROM crm_settings WHERE key='crm_stale_lead_days'")->fetchColumn();
    }

    public function saveStaleDays(string $days)
    {
        if (!$this->isAdmin()) {
            throw new RuntimeException('Só um administrador do CRM pode alterar este prazo.');
        }
        if (filter_var($days, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]) === false) {
            throw new RuntimeException('Indique um número inteiro positivo de dias.');
        }
        $stmt = $this->pdo->prepare("UPDATE crm_settings SET value=?, updated_by=?, updated_at=CURRENT_TIMESTAMP WHERE key='crm_stale_lead_days'");
        $stmt->execute([$days, (int)$this->user['id']]);
    }

    public function dashboard(): array {
        list($w,$p)=$this->visibilitySql('l'); $stale=(int)$this->pdo->query("SELECT value FROM crm_settings WHERE key='crm_stale_lead_days'")->fetchColumn();
        $q=$this->pdo->prepare('SELECT COUNT(*) total, SUM(CASE WHEN status NOT IN ("WON","LOST","CONVERTED") THEN 1 ELSE 0 END) active, SUM(CASE WHEN date(created_at)>=date("now","start of month") THEN 1 ELSE 0 END) new_month, SUM(CASE WHEN status NOT IN ("WON","LOST","CONVERTED") AND julianday("now")-julianday(COALESCE(last_activity_at,created_at))>=? THEN 1 ELSE 0 END) stale FROM crm_leads l WHERE '.$w);$q->execute(array_merge([$stale],$p));$leads=$q->fetch();
        $opp=$this->pdo->query('SELECT COUNT(CASE WHEN stage NOT IN ("WON","LOST") THEN 1 END) open_count, COALESCE(SUM(CASE WHEN stage NOT IN ("WON","LOST") THEN estimated_value ELSE 0 END),0) pipeline, COALESCE(SUM(CASE WHEN stage NOT IN ("WON","LOST") THEN estimated_value*probability/100.0 ELSE 0 END),0) weighted, COUNT(CASE WHEN stage="WON" THEN 1 END) won, COUNT(CASE WHEN stage="LOST" THEN 1 END) lost FROM crm_opportunities')->fetch();
        $uid=(int)$this->user['id'];$a=$this->pdo->prepare('SELECT COUNT(CASE WHEN status="PENDING" THEN 1 END) pending, COUNT(CASE WHEN status="PENDING" AND type="TASK" THEN 1 END) pending_tasks, COUNT(CASE WHEN status="PENDING" AND datetime(COALESCE(due_datetime,start_datetime))<datetime(?) THEN 1 END) overdue FROM crm_activities WHERE assigned_to=?');$a->execute([date("Y-m-d H:i:s"),$uid]);
        return ['leads'=>$leads,'opportunities'=>$opp,'activities'=>$a->fetch(),'customers'=>(int)$this->pdo->query('SELECT COUNT(*) FROM erp_customers WHERE is_active=1')->fetchColumn()];
    }
    public function activities(): array
    {
        list($leadVisibility, $leadParameters) = $this->visibilitySql();
        list($contactVisibility, $contactParameters) = $this->visibilitySql('cl');
        $stmt = $this->pdo->prepare("SELECT a.*, u.name creator_name, l.company AS lead_company,
                COALESCE(NULLIF(c.name, ''), co.name, NULLIF(c.company, ''), ec.name, cl.company,
                    NULLIF(c.email, ''), NULLIF(c.mobile, ''), NULLIF(c.phone, '')) AS contact_name
            FROM crm_activities a LEFT JOIN users u ON u.id = a.created_by
            LEFT JOIN crm_leads l ON a.related_type = 'lead' AND a.related_id = l.id AND $leadVisibility
            LEFT JOIN crm_contacts c ON a.related_type = 'contact' AND a.related_id = c.id
                AND (c.lead_id IS NULL OR EXISTS (SELECT 1 FROM crm_leads cl WHERE cl.id = c.lead_id AND $contactVisibility))
            LEFT JOIN crm_leads cl ON cl.id = c.lead_id
            LEFT JOIN erp_customers ec ON ec.id = c.customer_id
            LEFT JOIN crm_companies co ON co.id = COALESCE(c.company_id, cl.company_id)
                OR (c.company_id IS NULL AND cl.company_id IS NULL AND co.erp_customer_id = c.customer_id)
            WHERE a.assigned_to = ? ORDER BY CASE WHEN a.completed_at IS NULL THEN 0 ELSE 1 END, a.due_datetime");
        $stmt->execute(array_merge($leadParameters, $contactParameters, [(int)$this->user['id']]));
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function saveLead(array $input, int $id = 0): int
    {
        $uid = (int)$this->user['id'];
        $existing = $id ? ($this->leads([], $id)[0] ?? null) : null;
        if ($id && (!$existing || !$this->canEditLead($existing))) {
            throw new InvalidArgumentException('Não tem permissão para editar este lead.');
        }
        $values = CrmCommercialProfile::values($input);
        foreach (['company','contact_name','email','phone','mobile','tax_number','country','district','source','potential','segment','notes'] as $field) {
            if (array_key_exists($field, $input)) {
                $values[$field] = trim((string)$input[$field]);
            }
        }
        $companyId = (int)($input['company_id'] ?? 0);
        if ($companyId) {
            $company = $this->companies([], $companyId)[0] ?? null;
            if (!$company) {
                throw new InvalidArgumentException('Empresa indisponível.');
            }
            if (empty($values['company'])) {
                $values['company'] = $company['name'];
            }
        }
        if (array_key_exists('company_id', $input)) {
            $values['company_id'] = $companyId ?: null;
        }
        if (($values['company'] ?? $existing['company'] ?? '') === '') {
            throw new InvalidArgumentException('Indique a empresa do lead.');
        }
        if (isset($input['priority'])) {
            $values['priority'] = in_array($input['priority'], ['LOW', 'MEDIUM', 'HIGH'], true) ? $input['priority'] : 'MEDIUM';
        }
        if (isset($input['estimated_value'])) $values['estimated_value'] = (float)$input['estimated_value'];
        if (isset($input['probability'])) $values['probability'] = max(0, min(100, (int)$input['probability']));
        if (isset($input['expected_decision_date'])) $values['expected_decision_date'] = trim((string)$input['expected_decision_date']) ?: null;
        if ($id) {
            $this->updateRecord('crm_leads', $id, $values);
            return $id;
        }
        $setting = $this->pdo->prepare('SELECT leads_visibility FROM crm_user_settings WHERE user_id = ?');
        $setting->execute([$uid]);
        $id = $this->insertRecord('crm_leads', $values + [
            'created_by' => $uid, 'assigned_to' => $this->isAdmin() ? (int)($input['assigned_to'] ?? $uid) : $uid,
            'visibility' => $setting->fetchColumn() ?: 'private',
        ]);
        $this->timeline('lead', $id, 'CREATED', 'Lead criado');
        return $id;
    }

    public function canEditLead(array $lead): bool
    {
        $uid = (int)$this->user['id'];
        return $this->isAdmin() || (int)$lead['created_by'] === $uid || (int)$lead['assigned_to'] === $uid;
    }
    public function saveActivity(array $input): int
    {
        $uid = (int)$this->user['id'];
        $relatedType = (string)($input['related_type'] ?? '');
        $relatedId = (int)($input['related_id'] ?? 0) ?: null;
        if (array_key_exists('activity_target', $input)) {
            $target = $input['activity_target'];
            if ($target !== '' && (!is_string($target) || !preg_match('/^(lead|contact):([1-9][0-9]*)$/D', $target, $match)
                || !filter_var($match[2], FILTER_VALIDATE_INT))) {
                throw new InvalidArgumentException('Selecione um lead ou contacto válido.');
            }
            $relatedType = $target === '' ? '' : $match[1];
            $relatedId = $target === '' ? null : (int)$match[2];
        } elseif (array_key_exists('lead_id', $input)) {
            $lead = $input['lead_id'];
            $relatedId = $lead === '' ? null : filter_var($lead, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
            if ($relatedId === false) {
                throw new InvalidArgumentException('Selecione um lead válido.');
            }
            $relatedType = $relatedId ? 'lead' : '';
        }
        if ($relatedType === 'lead' && (!$relatedId || !$this->leads([], $relatedId))) {
            throw new InvalidArgumentException('O lead selecionado não está disponível.');
        }

        if ($relatedType === 'contact' && (!$relatedId || !$this->contacts('', 0, '', '', [], $relatedId))) {
            throw new InvalidArgumentException('O contacto selecionado não está disponível.');
        }

        $title = trim((string)$input['title']);
        if ($title === '') {
            throw new InvalidArgumentException('Indique o título da atividade.');
        }
        $this->pdo->beginTransaction();
        try {
            $id = $this->insertRecord('crm_activities', [
                'type' => (string)$input['type'], 'title' => $title,
                'description' => trim((string)($input['description'] ?? '')),
                'assigned_to' => (int)($input['assigned_to'] ?? $uid), 'created_by' => $uid,
                'related_type' => $relatedType, 'related_id' => $relatedId,
                'start_datetime' => trim((string)($input['start_datetime'] ?? '')) ?: null,
                'due_datetime' => trim((string)($input['due_datetime'] ?? '')) ?: null,
                'status' => 'PENDING', 'priority' => (string)($input['priority'] ?? 'MEDIUM'),
                'reminder_datetime' => trim((string)($input['reminder_datetime'] ?? '')) ?: null,
            ]);
            if ($relatedType !== '' && $relatedId) {
                $this->timeline($relatedType, $relatedId, (string)$input['type'], $title);
            }
            $this->pdo->commit();
        } catch (Throwable $exception) {
            $this->pdo->rollBack();
            throw $exception;
        }
        return $id;
    }
    public function agendaActivityData(array $data): array
    {
        $type = (string)($data['type'] ?? '');
        $title = trim((string)($data['title'] ?? ''));
        $priority = (string)($data['priority'] ?? 'MEDIUM');
        $deadline = trim((string)($data['due_datetime'] ?? ''));
        if (!isset(self::ACTIVITY_TYPES[$type]) || $title === '' || !in_array($priority, ['LOW', 'MEDIUM', 'HIGH'], true)) {
            throw new RuntimeException('Preencha o título e selecione um tipo e uma prioridade válidos.');
        }
        if ($deadline !== '') {
            $date = DateTime::createFromFormat('!Y-m-d\TH:i', $deadline);
            if (!$date || $date->format('Y-m-d\TH:i') !== $deadline) {
                throw new RuntimeException('Indique um prazo válido.');
            }
            $deadline = $date->format('Y-m-d H:i:s');
        }
        return [
            'type' => $type,
            'title' => $title,
            'description' => trim((string)($data['description'] ?? '')),
            'priority' => $priority,
            'due_datetime' => $deadline === '' ? null : $deadline,
        ];
    }

    public function editActivity(int $id, array $data)
    {
        $data = $this->agendaActivityData($data);
        $stmt = $this->pdo->prepare('UPDATE crm_activities SET type=?, title=?, description=?, priority=?, due_datetime=?, updated_at=CURRENT_TIMESTAMP WHERE id=? AND assigned_to=?');
        $stmt->execute(array_merge(array_values($data), [$id, (int)$this->user['id']]));
        if (!$stmt->rowCount()) {
            throw new RuntimeException('Atividade indisponível.');
        }
    }

    public function completeActivity(int $id)
    {
        $stmt = $this->pdo->prepare('UPDATE crm_activities SET status="COMPLETED", completed_at=CURRENT_TIMESTAMP, updated_at=CURRENT_TIMESTAMP WHERE id=? AND (assigned_to=? OR ?=1) AND status="PENDING"');
        $stmt->execute([$id, (int)$this->user['id'], $this->isAdmin() ? 1 : 0]);
        if (!$stmt->rowCount()) {
            throw new RuntimeException('Atividade indisponível ou já concluída.');
        }
    }

    public function moveOpportunity(int $id,string $stage) {$allowed=['NEW'=>10,'CONTACTED'=>20,'QUALIFIED'=>40,'PROPOSAL'=>60,'NEGOTIATION'=>80,'WON'=>100,'LOST'=>0];if(!isset($allowed[$stage]))throw new RuntimeException('Fase inválida.');$s=$this->pdo->prepare('SELECT stage,probability_manual FROM crm_opportunities WHERE id=?');$s->execute([$id]);$old=$s->fetch();if(!$old)throw new RuntimeException('Oportunidade não encontrada.');$this->pdo->prepare('UPDATE crm_opportunities SET stage=?,probability=CASE WHEN probability_manual=0 THEN ? ELSE probability END,updated_at=CURRENT_TIMESTAMP WHERE id=?')->execute([$stage,$allowed[$stage],$id]);$this->pdo->prepare('INSERT INTO crm_stage_history(opportunity_id,user_id,previous_stage,new_stage) VALUES (?,?,?,?)')->execute([$id,(int)$this->user['id'],$old['stage'],$stage]);}
    private function timeline(string $type,int $id,string $event,string $title) {$this->pdo->prepare('INSERT INTO crm_timeline(related_type,related_id,event_type,title,actor_id) VALUES (?,?,?,?,?)')->execute([$type,$id,$event,$title,(int)$this->user['id']]);}
}
