#!/usr/bin/env python3
"""Exercise Shopfloor and administration endpoints in an isolated PHP 7.0 installation."""

import http.cookiejar
import json
import os
from pathlib import Path
import re
import secrets
import shutil
import socket
import sqlite3
import subprocess
import tempfile
import time
import urllib.error
import urllib.parse
import urllib.request

ROOT = Path(__file__).resolve().parents[1]
PHP = os.environ.get("PHP70_BIN", "php")


def check(condition, message):
    assert condition, message
    print("PASS: " + message, flush=True)


def csrf(body):
    return re.search(r'name="_token" value="([^"]+)"', body).group(1)


class Client:
    def __init__(self, base):
        self.base = base
        self.opener = urllib.request.build_opener(
            urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar())
        )

    def request(self, path, data=None):
        encoded = urllib.parse.urlencode(data, doseq=True).encode() if data is not None else None
        try:
            response = self.opener.open(self.base + path, encoded, timeout=30)
        except urllib.error.HTTPError as error:
            response = error
        with response:
            return response.status, response.read().decode(), response.geturl()


def run(root, port, db, env):
    base = "http://127.0.0.1:{}/".format(port)
    admin = Client(base)
    for _ in range(40):
        try:
            status, body, _ = admin.request("install.php")
            break
        except urllib.error.URLError:
            time.sleep(0.15)
    else:
        raise RuntimeError("Servidor PHP indisponível.")

    password = secrets.token_urlsafe(24)
    status, body, _ = admin.request("install.php", dict(
        action="new", environment="development", name="Fixture Shopfloor",
        email="admin@example.invalid", password=password,
        csrf=re.search(r'name="csrf" value="([^"]+)"', body).group(1),
    ))
    check(status == 200 and "Ativação concluída" in body, "Instalação descartável")

    def php(code, *args):
        return subprocess.check_output([PHP, "-r", code, *args], cwd=root, env=env, text=True)

    def employee_login(client, email):
        _, body, _ = client.request("login.php")
        status, _, url = client.request("login.php", dict(
            action="login_password", email=email, password=password, _token=csrf(body),
        ))
        check(status == 200 and not url.endswith("login.php"), "Login existente de " + email)

    employee_login(admin, "admin@example.invalid")
    _, menu, _ = admin.request("hr.php")
    items = ['Visão geral RH', 'Acessos frequentes', 'Resultados', 'Pausas e paragens',
             'Dashboard de pausas', 'Export Payroll', 'Operação diária', 'Calendário',
             'Ausências', 'Férias', 'Banco de horas', 'Alertas RH', 'Gestão base', 'Utilizadores']
    pos = 0
    for label in items:
        pos = menu.index('>' + label + '<', pos) + 1
    check(True, "Ordem do menu RH de 11 de dezembro")
    _, settings, _ = admin.request("shopfloor_bot_settings.php")
    settings_token = csrf(settings)
    check(read(db, "SELECT is_active, pin_code_hash FROM shopfloor_technical_accounts") == [(0, None)],
          "Migração deixa a conta desativada e sem PIN")

    with sqlite3.connect(db) as conn:
        conn.executescript("""
            PRAGMA foreign_keys=ON;
            INSERT INTO users(name,email,password,access_profile,is_active)
                SELECT 'Operador','operador@example.invalid',password,'Produção',1 FROM users WHERE is_admin=1 LIMIT 1;
            INSERT INTO erp_operations(id,code,name) VALUES (101,'M1','Operação autorizada'),(102,'M2','Operação reservada'),
                (103,'CQ','Controlo pessoal');
            UPDATE erp_operations SET requires_quality=1 WHERE id=103;
            INSERT INTO erp_products(id,code,description) VALUES (101,'F-PROD','Produto teste');
            INSERT INTO erp_machines(id,code,name) VALUES (101,'M-BOT','Máquina de teste');
            INSERT INTO erp_work_centers(id,code,name,machine_id) VALUES (101,'P-BOT','Posto de teste',101),
                (102,'P-ALT','Posto alternativo',NULL);
            INSERT INTO erp_production_orders(id,order_number,product_id,planned_quantity) VALUES (101,'OF-BOT',101,20);
            INSERT INTO erp_production_order_operations(id,production_order_id,operation_id,sequence_no,
                work_center_id,primary_machine_id,allowed_machine_ids_json,requires_good_quantity)
                VALUES (101,101,101,10,101,101,'[101]',1),(102,101,102,20,101,101,'[101]',1),
                (103,101,103,30,101,101,'[101]',1);
            INSERT INTO erp_production_cost_rates(cost_type,reference_id,hourly_rate,is_active,valid_from,description)
                VALUES ('machine',101,60,1,'2020-01-01','Máquina'),('operator',NULL,20,1,'2020-01-01','Operador');
        """)

    pin = "{:06d}".format(secrets.randbelow(1000000))
    operation_ids = [101, 103]
    status, _, location = admin.request("shopfloor_bot_settings.php", dict(
        _token=settings_token, is_active=1, pin=pin, **{"operation_ids[]": operation_ids}
    ))
    check(status == 200 and "saved=1" in location, "Administrador configura PIN e permissões")
    stored_hash, = read(db, "SELECT pin_code_hash FROM shopfloor_technical_accounts")[0]
    check(stored_hash != pin and stored_hash.startswith("$2y$"), "PIN guardado com password_hash")

    normal = Client(base)
    employee_login(normal, "operador@example.invalid")
    _, shopfloor, _ = normal.request("shopfloor.php")
    normal.request("shopfloor.php", dict(_token=csrf(shopfloor), action="select_work_center", work_center_id=101))
    status, body, _ = normal.request("shopfloor.php", dict(
        _token=csrf(shopfloor), action="start_of_operation", po_operation_id=101, technical_account_id=1,
    ))
    check(status == 200 and "Não pode iniciar produção sem registar primeiro" in body
          and read(db, "SELECT COUNT(*) FROM erp_operation_time_entries") == [(0,)],
          "Colaborador sem entrada continua bloqueado, mesmo enviando ID técnico")
    status, _, _ = normal.request("shopfloor_bot_settings.php")
    check(status == 403, "Colaborador sem privilégios não pode gerir o bot")

    for login_url in ("login.php", "login.php?mode=pin"):
        status, page, _ = Client(base).request(login_url)
        check(status == 200 and 'href="login.php?mode=bot"' in page, "Bot ativo em " + login_url)
    status, page, url = normal.request("logout.php?next=pin")
    check(status == 200 and url.endswith("login.php?mode=pin") and 'href="login.php?mode=bot"' in page,
          "Terminar sessão pessoal devolve o teclado e o botão do bot")

    def bot_pin(client, value):
        _, keypad, _ = client.request("login.php?mode=bot")
        return client.request("login.php?mode=bot", dict(_token=csrf(keypad), action="login_pin", pin=value))

    wrong = "{:06d}".format((int(pin) + 1) % 1000000)
    _, body, _ = bot_pin(Client(base), wrong)
    check("PIN inválido" in body, "PIN inválido rejeitado")
    bot = Client(base)
    status, body, location = bot_pin(bot, pin)
    check(status == 200 and location.endswith("shopfloor.php") and "Bot de Shopfloor" in body and "gt-pin-session" in body,
          "Bot autenticado com PIN próprio")

    bot_token = csrf(body)

    def action(name, **kwargs):
        return bot.request("shopfloor.php", dict(_token=bot_token, action=name, **kwargs))

    status, body, _ = action("select_work_center", work_center_id=101)
    check(status == 200 and 'data-of-picker-form' in body and 'shopfloor-operation-grid' in body
          and 'shopfloor-operation-form-101' in body and 'Apenas acompanhamento' in body
          and 'shopfloor-operation-form-102' not in body and 'shopfloor-operation-form-103' not in body,
          "Bot usa a vista habitual de OF e operações com ações limitadas à etapa autorizada")
    check(all(value not in body for value in ('value="clock_entry"', 'value="start_break"',
              'value="submit_vacation"', 'value="submit_absence"', 'id="humanResourcesHeading"')),
          "Vista técnica sem controlos de ponto, pausas pessoais, férias ou ausências")
    status, _, _ = bot.request("shopfloor.php", dict(action="start_of_operation", po_operation_id=101))
    check(status == 419, "POST técnico exige o token CSRF")
    for action_name, fields in [
        ("start_of_operation", {"po_operation_id": 102}),
        ("start_of_operation", {"po_operation_id": 103}),
        ("clock_entry", {"entry_type": "entrada"}),
        ("clock_entry", {"entry_type": "saida"}),
        ("start_break", {}),
        ("submit_vacation", {}),
        ("submit_absence", {}),
        ("stop_of_operation", {"entry_id": 999}),
    ]:
        check(action(action_name, **fields)[0] == 403, "Endpoint nega {} {}".format(action_name, fields))
    for page in ("hr.php", "payroll.php", "users.php", "shopfloor_bot_settings.php", "erp.php"):
        status, _, location = bot.request(page)
        check(status in (401, 403) or location.endswith("/shopfloor.php"), "Sessão técnica vedada em " + page)

    status, body, _ = action("start_of_operation", po_operation_id=101)
    check(status == 200 and "Operação iniciada." in body, "Arranque sem picagem")
    entry_id, account_id, user_id, center_id = read(db, """
        SELECT id,technical_account_id,user_id,execution_work_center_id FROM erp_operation_time_entries
    """)[0]
    check((account_id, user_id, center_id) == (1, None, 101), "Execução com ator técnico e posto")
    action("select_work_center", work_center_id=102)
    check(action("pause_operation", entry_id=entry_id)[0] == 403, "POST não pode intervir a partir de outro posto")
    action("select_work_center", work_center_id=101)
    check("Operação pausada." in action("pause_operation", entry_id=entry_id)[1], "Registo de paragem de máquina")
    check("Operação retomada." in action("resume_operation", entry_id=entry_id)[1], "Retoma sem picagem")
    status, body, _ = action("stop_of_operation", entry_id=entry_id, quantity_good=17, quantity_rejected=3,
                             waste_reason="Desperdício de teste", notes="Observação")
    check(status == 200 and "Operação concluída e tempos registados" in body, "Conclusão com quantidades e observações")
    check(read(db, "SELECT quantity_good,quantity_rejected,notes FROM erp_operation_time_entries") == [(17.0, 3.0, "Observação")],
          "Quantidades e observações persistidas")
    check(read(db, "SELECT COUNT(*) FROM erp_operation_stoppages WHERE ended_at IS NOT NULL") == [(1,)]
          and read(db, "SELECT quantity,created_by FROM erp_operation_waste") == [(3.0, None)], "Paragem e desperdício persistidos")
    audit = read(db, """
        SELECT context_json FROM app_logs WHERE event_type LIKE 'shopfloor.production.%' AND created_at IS NOT NULL
    """)
    expected = dict(actor_type="technical_account", technical_account_id=1, work_center_id=101,
                    operation_id=101, production_order_operation_id=101, production_order_id=101,
                    time_entry_id=entry_id)
    check(len(audit) == 4 and all(json.loads(row[0]) == expected for row in audit), "Auditoria das quatro ações de produção")
    for table in ("shopfloor_time_entries", "erp_operation_execution_operators"):
        check(read(db, "SELECT COUNT(*) FROM " + table) == [(0,)], "Sem registos em " + table)
    check(read(db, "SELECT COUNT(*) FROM users") == [(2,)], "Conta técnica não aumenta o número de colaboradores")

    # Give the completed run one machine hour, independently of test execution speed.
    with sqlite3.connect(db) as conn:
        conn.execute("UPDATE erp_operation_time_entries SET started_at=datetime(ended_at,'-1 hour'),pause_seconds=0")
    metrics = json.loads(php('''
        require 'helpers.php';
        require 'production_dossier_service.php';
        require 'app/Services/BusinessIntelligence.php';
        $d = (new ProductionDossierService($pdo))->dossier(101);
        $bi = (new BusinessIntelligence($pdo, ['from'=>date('Y-m-d',time()-86400),'to'=>date('Y-m-d')], false))->payload();
        echo json_encode([$d['metrics'], array_column($d['costs']['rows'], 'actual', 'category'), $bi['charts']['labour_machine']]);
    '''))
    totals, costs, hours = metrics
    check(totals["good"] == 17 and totals["rejected"] == 3 and abs(totals["actual_minutes"] - 60) < 0.01,
          "Dossier inclui quantidades e duração da execução técnica")
    check(costs["Mão de obra"] == 0 and abs(costs["Máquina"] - 60) < 0.01
          and sum(float(row["productive"]) for row in hours) == 0
          and abs(sum(float(row["machine"]) for row in hours) - 1) < 0.01,
          "Dossier e BI incluem máquina e excluem mão de obra")

    _, body, _ = admin.request("shopfloor_bot_settings.php")
    signout = Client(base)
    bot_pin(signout, pin)
    status, page, url = signout.request("logout.php?next=pin")
    check(status == 200 and url.endswith("login.php?mode=pin"), "Terminar sessão técnica sem erro 500")
    new_pin = "{:06d}".format((int(pin) + 2) % 1000000)
    _, _, url = admin.request("shopfloor_bot_settings.php", dict(
        _token=csrf(body), is_active=1, pin=new_pin, **{"operation_ids[]": operation_ids},
    ))
    check("saved=1" in url, "Administrador altera o PIN")
    check(action("start_of_operation", po_operation_id=101)[2].endswith("login.php"),
          "Alteração do PIN invalida a sessão anterior")
    _, body, _ = bot_pin(Client(base), pin)
    check("PIN inválido" in body, "PIN anterior rejeitado")
    bot = Client(base)
    _, body, url = bot_pin(bot, new_pin)
    check(url.endswith("shopfloor.php"), "Novo PIN válido")
    bot_token = csrf(body)

    _, body, _ = admin.request("shopfloor_bot_settings.php")
    _, _, url = admin.request("shopfloor_bot_settings.php", dict(
        _token=csrf(body), **{"operation_ids[]": operation_ids},
    ))
    check("saved=1" in url, "Administrador desativa a conta")
    status, _, url = action("start_of_operation", po_operation_id=101)
    check(status in (401, 403) or url.endswith("login.php"), "Sessão existente rejeitada após desativação")
    _, body, _ = bot_pin(Client(base), new_pin)
    check("PIN inválido" in body, "PIN correto rejeitado com conta desativada")
    check('href="login.php?mode=bot"' not in Client(base).request("login.php")[1], "Conta desativada fica oculta")

    for _ in range(2):
        bot_pin(Client(base), wrong)
    _, body, _ = bot_pin(Client(base), wrong)
    check("Demasiadas tentativas" in body, "Limitação de tentativas do PIN")


def read(db, sql):
    with sqlite3.connect(db) as conn:
        return conn.execute(sql).fetchall()


def main():
    version = subprocess.check_output([PHP, "-r", "echo PHP_VERSION;"], text=True)
    check(version == "7.0.33", "PHP " + version)
    with tempfile.TemporaryDirectory(prefix="shopfloor-bot-test-") as directory:
        root = Path(directory) / "source"
        root.mkdir()
        files = subprocess.check_output(
            ["git", "ls-files", "--cached", "--others", "--exclude-standard", "-z"], cwd=ROOT
        ).decode().split("\0")
        for name in set(filter(None, files)):
            source = ROOT / name
            if source.is_file() and not name.startswith(("vendor/", "work/", "storage/")):
                dest = root / name
                dest.parent.mkdir(parents=True, exist_ok=True)
                shutil.copy2(source, dest)
        (root / "vendor").symlink_to(ROOT / "vendor", target_is_directory=True)
        db = root / "database.sqlite"
        env = dict(os.environ, APP_ENV="development", GESTISSER_DB_PATH=str(db))
        with socket.socket() as sock:
            sock.bind(("127.0.0.1", 0))
            port = sock.getsockname()[1]
        with tempfile.TemporaryFile() as log:
            server = subprocess.Popen([PHP, "-S", "127.0.0.1:{}".format(port), "-t", str(root)],
                                      cwd=root, env=env, stdout=log, stderr=log)
            try:
                run(root, port, db, env)
            except Exception:
                log.seek(0)
                print(log.read().decode(errors="replace")[-6000:])
                raise
            finally:
                server.terminate()
                server.wait(timeout=10)


if __name__ == "__main__":
    main()
