<?php
declare(strict_types=1);

$shopfloor = (string) file_get_contents(__DIR__ . '/../shopfloor.php');
$header = (string) file_get_contents(__DIR__ . '/../partials/header.php');
$styles = (string) file_get_contents(__DIR__ . '/../assets/styles.css');

function operation_flow_check(bool $condition, string $message)
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

operation_flow_check(strpos($shopfloor, 'allowed_work_center_ids_json') !== false, 'Os vários postos de arranque não são considerados no Shopfloor.');
operation_flow_check(strpos($shopfloor, 'new RoutingService') === false && strpos($shopfloor, 'syncPendingOrderOperations') === false, 'O Shopfloor não deve sincronizar routings ao navegar e disputar a escrita SQLite.');
operation_flow_check(strpos($shopfloor, 'ProductionOrderStatusService::syncAll') !== false, 'O estado das OF deve continuar a acompanhar os tempos registados.');
operation_flow_check(strpos($shopfloor, 'Esta operação precisa de uma máquina') !== false, 'O requisito de máquina não é validado no arranque.');
operation_flow_check(strpos($shopfloor, 'Indique a quantidade produzida antes de concluir a operação.') === false, 'A conclusão ainda exige quantidade superior a zero.');
operation_flow_check(strpos($shopfloor, 'COALESCE(te.quantity_good, 0) + COALESCE(te.quantity_rejected, 0)') !== false, 'A quantidade anterior deixa de ser reconhecida quando uma das parcelas é nula.');
operation_flow_check(strpos($shopfloor, "['requires_good_quantity']") !== false, 'A configuração de recolha de quantidade da operação não é respeitada.');
operation_flow_check(strpos($shopfloor, 'COALESCE(opo.requires_good_quantity,op.requires_good_quantity) requires_good_quantity') !== false, 'A configuração de quantidades específica do artigo não prevalece no Shopfloor.');
operation_flow_check(strpos((string) file_get_contents(__DIR__ . '/../erp_routing.php'), 'name="requires_good_quantity"') !== false, 'O routing do artigo não permite configurar se a operação recolhe quantidades.');
operation_flow_check(strpos($shopfloor, "'100%'") !== false && strpos($shopfloor, 'shopfloor_format_quantity') !== false, 'O estado concluído não apresenta quantidade ou percentagem.');
operation_flow_check(strpos($shopfloor, '$allowedMachineIds[0]') !== false, 'O arranque não recupera uma máquina autorizada quando não existe máquina principal.');
operation_flow_check(strpos($shopfloor, 'Já existe uma operação em curso.') !== false, 'O colaborador pode arrancar duas operações em simultâneo.');
operation_flow_check(strpos($shopfloor, 'shopfloor_pause_active_operation') !== false, 'A paragem da produção não está ligada ao ponto e às pausas.');
operation_flow_check(strpos($header, 'name="stop_machine"') !== false, 'Falta a aprovação de paragem da máquina.');
operation_flow_check(strpos($shopfloor, 'data-production-timer') !== false, 'Falta a contagem visível do tempo de produção.');
operation_flow_check(strpos($shopfloor, 'Retomar produção') !== false, 'Falta a ação para retomar uma operação pausada.');
operation_flow_check(strpos($shopfloor, 'shopfloor-checklist-modal') !== false, 'A checklist de arranque não abre numa pop-up responsiva.');
operation_flow_check(strpos($shopfloor, 'data-bs-target="#operationChecklistModal-') === false, 'O botão Arrancar ainda abre a checklist antes de iniciar a produção.');
operation_flow_check(strpos($shopfloor, 'data-auto-show-checklist') !== false, 'A checklist não abre automaticamente depois do arranque.');
operation_flow_check(strpos($shopfloor, 'Validar checklist e continuar') !== false, 'A pop-up não permite validar a checklist e continuar.');
operation_flow_check(strpos($shopfloor, 'data-productivity-quantity') !== false, 'A quantidade produzida não alimenta o indicador de produtividade.');
operation_flow_check(strpos($shopfloor, 'data-productivity-value') !== false, 'Falta o indicador previsto/real de produtividade.');
operation_flow_check(strpos($shopfloor, 'shopfloor_productivity_percentage') !== false && strpos($shopfloor, 'Math.min(200, (quantity * plannedMinutes) / (plannedQuantity * actualMinutes) * 100)') !== false, 'A produtividade não compara a quantidade produzida com o intervalo de tempo realizado ou não respeita o limite de 200%.');
operation_flow_check(preg_match('/function\s+shopfloor_productivity_percentage\s*\([^)]*\)\s*:\s*\?/', $shopfloor) !== 1, 'O cálculo de produtividade usa um tipo de retorno anulável incompatível com PHP 7.0.');
operation_flow_check(strpos($shopfloor, 'data-planned-minutes') !== false && strpos($shopfloor, 'data-actual-minutes') !== false, 'O indicador de produtividade não recebe os tempos previsto e realizado.');
operation_flow_check(strpos($shopfloor, "percentage >= 100") !== false && strpos($shopfloor, "percentage >= 90 && percentage < 100") !== false && strpos($shopfloor, "percentage >= 80 && percentage < 90") !== false && strpos($shopfloor, "percentage < 80") !== false, 'As cores da produtividade não respeitam os intervalos definidos.');
operation_flow_check(strpos($shopfloor, 'OK /') !== false && strpos($shopfloor, 'NOK /') !== false && strpos($shopfloor, ' OF') !== false, 'O detalhe da produtividade não apresenta OK, NOK e OF.');
operation_flow_check(strpos($shopfloor, 'placeholder="NOK"') !== false && strpos($shopfloor, 'placeholder="Motivo NOK"') !== false, 'A recolha ainda utiliza terminologia antiga em vez de NOK.');
operation_flow_check(strpos($shopfloor, 'register_material_consumption') !== false && strpos($shopfloor, 'data-consumption-unit') !== false, 'Falta o registo de consumo com unidade dinâmica.');
operation_flow_check(strpos($shopfloor, 'erp_production_order_material_reservations') !== false && strpos($shopfloor, 'missingOperationConsumption') !== false, 'A conclusão da quantidade prevista não exige os consumos da operação.');
operation_flow_check(strpos($shopfloor, 'DELETE FROM erp_production_consumptions') === false && strpos($shopfloor, 'Consumos reais da operação') !== false, 'O histórico de consumos pode ser apagado ou não é apresentado.');
operation_flow_check(strpos($shopfloor, 'data-consumption-mode="ROLL"') !== false && strpos($shopfloor, 'data-consumption-mode="INK"') !== false && strpos($shopfloor, 'data-consumption-mode="DIRECT"') !== false, 'Os três fluxos industriais de consumo não estão disponíveis.');
operation_flow_check(preg_match('/foreach\s*\([^)]*\bas\s*\[/', $shopfloor) !== 1, 'O Shopfloor usa destructuring em foreach, incompatível com PHP 7.0.');
operation_flow_check(strpos($shopfloor, 'operação retomada automaticamente') !== false, 'A operação não é retomada automaticamente no fim da pausa.');
operation_flow_check(strpos($shopfloor, "json_each(CASE WHEN json_valid(center_op.allowed_machine_ids_json)") !== false, 'As OF não são disponibilizadas nos centros das máquinas alternativas.');
operation_flow_check(strpos($shopfloor, "AND opo.work_center_id=?") === false, 'A lista da OF continua a ocultar operações de outros centros de trabalho.');
operation_flow_check(strpos($shopfloor, 'Apenas acompanhamento') !== false, 'As operações não executáveis não são apresentadas em modo de acompanhamento.');
operation_flow_check(strpos($shopfloor, 'shopfloor_operation_can_run_at_work_center') !== false, 'O arranque não valida máquinas alternativas do centro de trabalho.');
operation_flow_check(strpos($shopfloor, '$machineId = 0') !== false && strpos($shopfloor, "['labour_time_only']") !== false, 'O arranque não permite contabilizar exclusivamente o tempo do colaborador.');
operation_flow_check(strpos((string) file_get_contents(__DIR__ . '/../erp_operations.php'), 'select-all-operation-machines') !== false, 'A edição da operação não permite selecionar todas as máquinas.');
operation_flow_check(strpos($shopfloor, 'shopfloor-operation-grid') !== false, 'As operações não são apresentadas numa grelha de cards responsiva.');
operation_flow_check(strpos($shopfloor, 'shopfloor-operation-card') !== false, 'Falta o card individual de operação para tablet.');
operation_flow_check(strpos($shopfloor, '<table class="table table-sm shopfloor-table"') === false, 'As operações continuam a ser apresentadas em tabela.');
operation_flow_check(strpos($styles, '.shopfloor-operation-grid { grid-template-columns: repeat(3, minmax(0, 1fr)); }') !== false, 'A grelha de operações não apresenta três cards por linha em tablet horizontal.');

$breakModal = strstr($header, 'id="navbarBreakModal"');
operation_flow_check($breakModal !== false && strpos(strstr($breakModal, '</form>', true), 'href="logout.php?next=pin"') !== false, 'A janela da paragem deve permitir trocar de utilizador sem submeter o formulário.');
operation_flow_check(strpos($header, 'b.user_id = ? AND b.ended_at IS NULL') !== false && strpos($breakModal, 'showActiveBreakModal();') !== false, 'A paragem aberta do utilizador deve reaparecer em primeiro plano.');
operation_flow_check(strpos($shopfloor, '$pendingAnnouncementAck && !$activeBreakEntry') !== false && strpos($shopfloor, "\$action !== 'stop_break' && \$pendingAnnouncementForAck") !== false, 'O comunicado deve aguardar até ser possível terminar a paragem.');

echo "Fluxo de operações do Shopfloor validado.\n";
