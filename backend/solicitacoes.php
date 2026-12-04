<?php
header('Content-Type: application/json; charset=utf-8');
require 'db.php';

function sincronizarAprovadas(PDO $pdo) {
    $colsRet = $pdo->query("SHOW COLUMNS FROM retiradas")->fetchAll(PDO::FETCH_COLUMN);
    $colUser   = in_array('funcionario_id', $colsRet) ? 'funcionario_id' : (in_array('usuario_id', $colsRet) ? 'usuario_id' : null);
    $colData   = in_array('data_retirada', $colsRet) ? 'data_retirada' : (in_array('data_hora', $colsRet) ? 'data_hora' : (in_array('criado_em', $colsRet) ? 'criado_em' : null));
    $colMotivo = in_array('justificativa', $colsRet) ? 'justificativa' : (in_array('motivo', $colsRet) ? 'motivo' : null);

    if (!$colUser) return;

    $aprovadas = $pdo->query("SELECT * FROM solicitacoes WHERE LOWER(status) = 'aprovado'")->fetchAll(PDO::FETCH_ASSOC);

    foreach ($aprovadas as $s) {
        $uid  = (int)($s['funcionario_id'] ?? $s['usuario_id'] ?? 0);
        $eid  = (int)($s['epi_id'] ?? 0);
        $data = $s['data_solicitacao'] ?? date('Y-m-d H:i:s');

        if ($uid <= 0 || $eid <= 0) continue;

        if ($colData) {
            $chk = $pdo->prepare("SELECT id FROM retiradas WHERE $colUser = ? AND epi_id = ? AND $colData = ? LIMIT 1");
            $chk->execute([$uid, $eid, $data]);
        } else {
            $chk = $pdo->prepare("SELECT id FROM retiradas WHERE $colUser = ? AND epi_id = ? LIMIT 1");
            $chk->execute([$uid, $eid]);
        }

        if ($chk->fetch()) continue;

        $motivoTexto = trim(($s['motivo'] ?? '') . (!empty($s['justificativa']) ? ' - ' . $s['justificativa'] : ''));
        if ($motivoTexto === '') $motivoTexto = 'Solicitação Aprovada';

        $campos = [$colUser, 'epi_id'];
        $vals   = [$uid, $eid];

        if (in_array('funcionario_nome', $colsRet)) { $campos[] = 'funcionario_nome'; $vals[] = $s['funcionario_nome'] ?? ''; }
        if (in_array('epi_nome', $colsRet))         { $campos[] = 'epi_nome';         $vals[] = $s['epi_nome'] ?? ''; }
        if (in_array('quantidade', $colsRet))       { $campos[] = 'quantidade';       $vals[] = 1; }
        if ($colMotivo)                             { $campos[] = $colMotivo;         $vals[] = $motivoTexto; }
        if (in_array('origem', $colsRet))           { $campos[] = 'origem';           $vals[] = 'Solicitação Online'; }
        if (in_array('data_retirada', $colsRet) && $colData !== 'data_retirada') {
            $campos[] = 'data_retirada';
            $vals[] = $data;
        }
        if ($colData)                               { $campos[] = $colData;           $vals[] = $data; }

        $ph = implode(', ', array_fill(0, count($campos), '?'));
        $pdo->prepare("INSERT INTO retiradas (" . implode(', ', $campos) . ") VALUES ($ph)")->execute($vals);
    }
}

$method = $_SERVER['REQUEST_METHOD'];
$raw    = file_get_contents('php://input');
$json   = json_decode($raw, true);
$data   = array_merge($_GET, $_POST, is_array($json) ? $json : []);

try {
    sincronizarAprovadas($pdo);

    if ($method === 'GET') {
        $uid    = $data['funcionario_id'] ?? $data['usuario_id'] ?? '';
        $status = strtolower(trim($data['status'] ?? ''));

        $where  = [];
        $params = [];

        if ($uid !== '') {
            $where[]  = "funcionario_id = ?";
            $params[] = (int)$uid;
        }
        if ($status !== '' && $status !== 'todos') {
            $where[]  = "LOWER(status) = ?";
            $params[] = $status;
        }

        $sql = "SELECT * FROM solicitacoes";
        if (!empty($where)) {
            $sql .= " WHERE " . implode(" AND ", $where);
        }
        $sql .= " ORDER BY id DESC";

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        foreach ($rows as &$r) {
            $r['usuario_id'] = $r['funcionario_id'];
            $r['data_hora']  = isset($r['data_solicitacao']) ? date('d/m/Y H:i', strtotime($r['data_solicitacao'])) : '';
        }

        echo json_encode($rows);
        exit;
    }

    $id   = (int)($data['id'] ?? $data['solicitacao_id'] ?? 0);
    $acao = strtolower(trim($data['status'] ?? $data['acao'] ?? $data['action'] ?? ''));

    // 1. Gestor Aprovando ou Negando uma solicitação
    if ($id > 0 && $acao !== '') {
        $novoStatus = (strpos($acao, 'aprov') !== false) ? 'aprovado' : 'recusado';
        $stmtSol = $pdo->prepare("SELECT * FROM solicitacoes WHERE id = ? LIMIT 1");
        $stmtSol->execute([$id]);
        $sol = $stmtSol->fetch(PDO::FETCH_ASSOC);

        if (!$sol) {
            http_response_code(404);
            echo json_encode(["status" => "erro", "mensagem" => "Solicitação não encontrada."]);
            exit;
        }

        $pdo->prepare("UPDATE solicitacoes SET status = ? WHERE id = ?")->execute([$novoStatus, $id]);

        if ($novoStatus === 'aprovado' && strtolower($sol['status']) !== 'aprovado') {
            $pdo->prepare("UPDATE epis SET quantidade = GREATEST(0, quantidade - 1) WHERE id = ?")->execute([$sol['epi_id']]);
            sincronizarAprovadas($pdo);
        }

        echo json_encode(["status" => "ok", "sucesso" => true, "novo_status" => $novoStatus]);
        exit;
    }

    // 2. Funcionário criando uma nova solicitação
    $uid      = (int)($data['funcionario_id'] ?? $data['usuario_id'] ?? 0);
    $uNomeEnv = trim($data['funcionario_nome'] ?? '');
    $eid      = (int)($data['epi_id'] ?? 0);
    $eNomeEnv = trim($data['epi_name'] ?? $data['epi'] ?? '');
    $motivo   = trim($data['motivo'] ?? 'Troca por Desgaste Natural');
    $justif   = trim($data['justificativa'] ?? '');

    // Se o ID do usuário não veio na sessão, busca pelo nome no banco
    if ($uid <= 0 && $uNomeEnv !== '') {
        $stmtBU = $pdo->prepare("SELECT id FROM usuarios WHERE LOWER(TRIM(nome)) = LOWER(?) LIMIT 1");
        $stmtBU->execute([$uNomeEnv]);
        $uid = (int)$stmtBU->fetchColumn();
    }

    // Descobre qual é a coluna de nome na tabela epis (nome, equipamento, etc.)
    $colsEpis = $pdo->query("SHOW COLUMNS FROM epis")->fetchAll(PDO::FETCH_COLUMN);
    $colNomeEpi = in_array('nome', $colsEpis) ? 'nome' : (in_array('equipamento', $colsEpis) ? 'equipamento' : (in_array('descricao', $colsEpis) ? 'descricao' : $colsEpis[1]));

    if ($eid <= 0 && $eNomeEnv !== '') {
        $stmtBusca = $pdo->prepare("SELECT id FROM epis WHERE LOWER(TRIM($colNomeEpi)) = LOWER(?) LIMIT 1");
        $stmtBusca->execute([$eNomeEnv]);
        $eid = (int)$stmtBusca->fetchColumn();

        if ($eid <= 0) {
            $stmtLike = $pdo->prepare("SELECT id FROM epis WHERE $colNomeEpi LIKE ? LIMIT 1");
            $stmtLike->execute(['%' . $eNomeEnv . '%']);
            $eid = (int)$stmtLike->fetchColumn();
        }
    }

    if ($uid <= 0) {
        http_response_code(400);
        echo json_encode(["status" => "erro", "mensagem" => "Sessão expirada. Clique em Sair e entre novamente."]);
        exit;
    }

    if ($eid <= 0) {
        http_response_code(400);
        echo json_encode(["status" => "erro", "mensagem" => "EPI não localizado no banco: " . $eNomeEnv]);
        exit;
    }

    $stmtU = $pdo->prepare("SELECT nome FROM usuarios WHERE id = ? LIMIT 1");
    $stmtU->execute([$uid]);
    $uNome = $stmtU->fetchColumn() ?: ($uNomeEnv !== '' ? $uNomeEnv : 'Colaborador');

    $stmtE = $pdo->prepare("SELECT $colNomeEpi FROM epis WHERE id = ? LIMIT 1");
    $stmtE->execute([$eid]);
    $eNome = $stmtE->fetchColumn() ?: ($eNomeEnv !== '' ? $eNomeEnv : 'EPI');

    $stmtIns = $pdo->prepare("
    
        INSERT INTO solicitacoes (funcionario_id, funcionario_nome, epi_id, epi_nome, motivo, justificativa, status, data_solicitacao)
        VALUES (?, ?, ?, ?, ?, ?, 'pendente', NOW())
    ");
    // 1. Bloqueia se já existir solicitação PENDENTE do mesmo EPI para o utilizador
    $stmtPend = $pdo->prepare("SELECT id FROM solicitacoes WHERE funcionario_id = ? AND epi_nome = ? AND status = 'pendente' LIMIT 1");$stmtPend->execute([$uid, $eNome]);
if ($stmtPend->fetch()) {
    http_response_code(400);
    echo json_encode(["status" => "erro", "mensagem" => "Já possui uma solicitação pendente para este EPI. Aguarde a resposta do gestor."]);
    exit;
}

// 2. Exige justificativa se houve aprovação nos últimos 21 dias
$stmtTrava = $pdo->prepare("
    SELECT DATEDIFF(NOW(), data_solicitacao) AS dias
    FROM solicitacoes
    WHERE funcionario_id = ? AND epi_nome = ? AND status = 'aprovado'
    ORDER BY data_solicitacao DESC LIMIT 1
");
$stmtTrava->execute([$uid, $eNome]);
$ultima = $stmtTrava->fetch(PDO::FETCH_ASSOC);
if ($ultima && intval($ultima['dias']) < 21 && trim($justif) === '') {
    http_response_code(400);
    echo json_encode(["status" => "erro", "mensagem" => "Trava de 21 dias ativa (última retirada há {$ultima['dias']} dia(s)). A justificativa é obrigatória!"]);
    exit;
}
    $stmtIns->execute([$uid, $uNome, $eid, $eNome, $motivo, $justif]);

    echo json_encode(["status" => "ok", "sucesso" => true, "mensagem" => "Solicitação enviada com sucesso!"]);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(["status" => "erro", "mensagem" => $e->getMessage()]);
}
?>