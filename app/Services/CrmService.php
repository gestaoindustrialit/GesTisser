<?php
declare(strict_types=1);

class CrmService
{
    const ACTIVITY_TYPES = [
        'CALL' => 'Chamada', 'EMAIL' => 'Email', 'MEETING' => 'Reunião',
        'TASK' => 'Tarefa', 'FOLLOW_UP' => 'Seguimento', 'QUOTE' => 'Proposta',
        'NOTE' => 'Nota', 'OTHER' => 'Outra',
    ];

    private $pdo;
    private $user;
    public function __construct(PDO $pdo, array $user) { $this->pdo=$pdo; $this->user=$user; }
    public function canView(): bool { return (int)($this->user['is_admin']??0)===1 || gt_erp_user_can($this->pdo,$this->user,'crm.view'); }
    public function isAdmin(): bool { return (int)($this->user['is_admin']??0)===1 || gt_erp_user_can($this->pdo,$this->user,'crm.admin'); }
    public function visibilitySql(string $alias='l'): array {
        if ($this->isAdmin()) return ['1=1',[]];
        return ['('.$alias.'.visibility="shared" OR '.$alias.'.created_by=? OR '.$alias.'.assigned_to=?)',[(int)$this->user['id'],(int)$this->user['id']]];
    }
    public function leads(): array { list($w,$p)=$this->visibilitySql(); $s=$this->pdo->prepare('SELECT l.*,u.name assigned_name FROM crm_leads l LEFT JOIN users u ON u.id=l.assigned_to WHERE '.$w.' ORDER BY l.updated_at DESC');$s->execute($p);return $s->fetchAll(); }
    public function canManage(): bool
    {
        return $this->canView() && ($this->isAdmin() || gt_erp_user_can($this->pdo, $this->user, 'crm.manage'));
    }

    public function contacts(string $search, int $page, string $sector = '', string $country = ''): array
    {
        list($visibility, $parameters) = $this->visibilitySql();
        $countrySql = "COALESCE(NULLIF(trim(c.country), ''), NULLIF(trim(l.country), ''), trim(customer.country))";
        $query = $this->pdo->prepare(
            'SELECT c.*, COALESCE(c.company, customer.name, l.company) AS company_name, '.$countrySql.' AS company_country
             FROM crm_contacts c
             LEFT JOIN crm_leads l ON l.id = c.lead_id
             LEFT JOIN erp_customers customer ON customer.id = c.customer_id
             WHERE (c.lead_id IS NULL OR ' . $visibility . ')
               AND (? = \'\' OR instr(lower(c.name), lower(?)) > 0
                    OR instr(lower(COALESCE(c.company, customer.name, l.company)), lower(?)) > 0
                    OR instr(lower(c.email), lower(?)) > 0)
               AND (? = \'\' OR instr(lower(c.sector), lower(?)) > 0)
               AND (? = \'\' OR instr(lower('.$countrySql.'), lower(?)) > 0)
             ORDER BY c.id DESC LIMIT 26 OFFSET ' . (($page - 1) * 25)
        );
        $query->execute(array_merge($parameters, [$search, $search, $search, $search, $sector, $sector, $country, $country]));
        return $query->fetchAll(PDO::FETCH_ASSOC);
    }

    public function importContacts(array $contacts): array
    {
        if (!$this->canManage()) {
            throw new InvalidArgumentException('Não tem permissão para importar contactos.');
        }
        $insert = $this->pdo->prepare(
            'INSERT INTO crm_contacts (name, company, job_title, department, email, phone, mobile, notes, sector, country, card_address, created_by)
             SELECT :name, :company, :job, :department, :email, :phone, :mobile, :notes, :sector, :country, :address, :user
             WHERE NOT EXISTS (
                 SELECT 1 FROM crm_contacts
                 WHERE lead_id IS NULL AND customer_id IS NULL
                   AND (:country = \'\' OR COALESCE(trim(country), \'\') = :country COLLATE NOCASE)
                   AND ((:email <> \'\' AND lower(trim(email)) = lower(:email))
                    OR (:email = \'\' AND COALESCE(email, \'\') = \'\'
                        AND name = :name COLLATE NOCASE AND COALESCE(company, \'\') = :company COLLATE NOCASE
                        AND COALESCE(phone, \'\') = :phone AND COALESCE(mobile, \'\') = :mobile))
             )'
        );
        $imported = 0;
        $this->pdo->beginTransaction();
        try {
            foreach ($contacts as $contact) {
                $insert->execute([
                    'name' => $contact['nome'],
                    'company' => $contact['empresa'],
                    'job' => $contact['cargo'],
                    'department' => $contact['departamento'],
                    'email' => $contact['email'],
                    'phone' => $contact['telefone'],
                    'mobile' => $contact['telemovel'],
                    'notes' => $contact['notas'],
                    'sector' => $contact['setor'] ?? '',
                    'country' => $contact['pais'] ?? '',
                    'address' => $contact['morada'] ?? '',
                    'user' => (int)$this->user['id'],
                ]);
                $imported += $insert->rowCount();
            }
            $this->pdo->commit();
        } catch (Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
        return ['imported' => $imported, 'duplicates' => count($contacts) - $imported];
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
        list($w,$p)=$this->visibilitySql('l'); $stale=$this->staleDays();
        $q=$this->pdo->prepare('SELECT COUNT(*) total, SUM(CASE WHEN status NOT IN ("WON","LOST","CONVERTED") THEN 1 ELSE 0 END) active, SUM(CASE WHEN date(created_at)>=date("now","start of month") THEN 1 ELSE 0 END) new_month, SUM(CASE WHEN status NOT IN ("WON","LOST","CONVERTED") AND julianday("now")-julianday(COALESCE(last_activity_at,created_at))>=? THEN 1 ELSE 0 END) stale FROM crm_leads l WHERE '.$w);$q->execute(array_merge([$stale],$p));$leads=$q->fetch();
        $opp=$this->pdo->query('SELECT COUNT(CASE WHEN stage NOT IN ("WON","LOST") THEN 1 END) open_count, COALESCE(SUM(CASE WHEN stage NOT IN ("WON","LOST") THEN estimated_value ELSE 0 END),0) pipeline, COALESCE(SUM(CASE WHEN stage NOT IN ("WON","LOST") THEN estimated_value*probability/100.0 ELSE 0 END),0) weighted, COUNT(CASE WHEN stage="WON" THEN 1 END) won, COUNT(CASE WHEN stage="LOST" THEN 1 END) lost FROM crm_opportunities')->fetch();
        $uid=(int)$this->user['id'];$a=$this->pdo->prepare('SELECT COUNT(CASE WHEN status="PENDING" THEN 1 END) pending, COUNT(CASE WHEN status="PENDING" AND type="TASK" THEN 1 END) pending_tasks, COUNT(CASE WHEN status="PENDING" AND datetime(COALESCE(due_datetime,start_datetime))<datetime(?) THEN 1 END) overdue FROM crm_activities WHERE assigned_to=?');$a->execute([date("Y-m-d H:i:s"),$uid]);
        return ['leads'=>$leads,'opportunities'=>$opp,'activities'=>$a->fetch(),'customers'=>(int)$this->pdo->query('SELECT COUNT(*) FROM erp_customers WHERE is_active=1')->fetchColumn()];
    }
    public function activities(): array {$s=$this->pdo->prepare('SELECT a.*,u.name creator_name FROM crm_activities a LEFT JOIN users u ON u.id=a.created_by WHERE a.assigned_to=? ORDER BY CASE WHEN a.completed_at IS NULL THEN 0 ELSE 1 END,due_datetime');$s->execute([(int)$this->user['id']]);return $s->fetchAll();}
    public function saveLead(array $d): int {
        $uid=(int)$this->user['id'];$assigned=(int)($d['assigned_to']??$uid);if(!$this->isAdmin())$assigned=$uid;
        $visibility=$this->leadVisibility();
        $s=$this->pdo->prepare('INSERT INTO crm_leads(company,contact_name,email,phone,mobile,website,tax_number,country,district,locality,source,status,priority,potential,estimated_value,probability,segment,notes,expected_decision_date,created_by,assigned_to,visibility) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
        $s->execute([trim((string)$d['company']),trim((string)($d['contact_name']??'')),trim((string)($d['email']??'')),trim((string)($d['phone']??'')),trim((string)($d['mobile']??'')),trim((string)($d['website']??'')),trim((string)($d['tax_number']??'')),trim((string)($d['country']??'')),trim((string)($d['district']??'')),trim((string)($d['locality']??'')),trim((string)($d['source']??'')),'NEW',(string)($d['priority']??'MEDIUM'),trim((string)($d['potential']??'')),(float)($d['estimated_value']??0),max(0,min(100,(int)($d['probability']??10))),trim((string)($d['segment']??'')),trim((string)($d['notes']??'')),trim((string)($d['expected_decision_date']??''))?:null,$uid,$assigned,$visibility]);
        $id=(int)$this->pdo->lastInsertId();$this->timeline('lead',$id,'CREATED','Lead criado');return $id;
    }
    public function saveActivity(array $d): int {$uid=(int)$this->user['id'];$s=$this->pdo->prepare('INSERT INTO crm_activities(type,title,description,assigned_to,created_by,related_type,related_id,start_datetime,due_datetime,status,priority,reminder_datetime) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)');$s->execute([(string)$d['type'],trim((string)$d['title']),trim((string)($d['description']??'')),(int)($d['assigned_to']??$uid),$uid,(string)($d['related_type']??''),(int)($d['related_id']??0)?:null,trim((string)($d['start_datetime']??''))?:null,trim((string)($d['due_datetime']??''))?:null,'PENDING',(string)($d['priority']??'MEDIUM'),trim((string)($d['reminder_datetime']??''))?:null]);$id=(int)$this->pdo->lastInsertId();if(!empty($d['related_type'])&&!empty($d['related_id']))$this->timeline((string)$d['related_type'],(int)$d['related_id'],(string)$d['type'],trim((string)$d['title']));return $id;}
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
