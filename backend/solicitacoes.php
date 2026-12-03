<?php
header('Content-Type: application/json; charset=utf-8');
require 'db.php';

$method = $_SERVER['REQUEST_METHOD'];

// Descobre quais colunas realmente existem na tabela solicitacoes
$colunas = $pdo->query("SHOW COLUMNS FROM solicitacoes")->fetchAll(PDO::FETCH_COLUMN);
$colUsuario = in_array('funcionario_id', $colunas) ? 'funcionario_id' : 'usuario_id';

// Listar solicitações
if ($method === 'GET') {
    try {
        $funcionarioId = $_GET['funcionario_id'] ?? $_GET['usuario_id'] ?? null;

        $selectFuncionario = in_array('funcionario_nome', $colunas)
            ? "COALESCE(s.funcionario_nome, u.nome) AS funcionario_nome"
            : "u.nome AS funcionario_nome";

        $joinEpi = in_array('epi_id', $colunas) ? "LEFT JOIN epis e ON s.epi_id = e.id" : "";
        $selectEpi = in_array('epi_nome', $colunas)
            ? (in_array('epi_id', $colunas) ? "COALESCE(s.epi_nome, e.nome) AS epi_nome" : "s.epi_nome")
            : "e.nome AS epi_nome";

        $sql = "
            SELECT s.*, {$selectFuncionario}, {$selectEpi}
            FROM solicitacoes s
            LEFT JOIN usuarios u ON s.{$colUsuario} = u.id
            {$joinEpi}
        ";

        if ($funcionarioId) {
            $sql .= " WHERE s.{$colUsuario} = ? ORDER BY s.id DESC";
            $stmt = $pdo->prepare($sql);
            $stmt->execute([$funcionarioId]);
        } else {
            $sql .= " ORDER BY s.id DESC";
            $stmt = $pdo->query($sql);
        }

        echo json_encode($stmt->fetchAll());
    } catch (PDOException $e) {
        http_response_code(500);
        echo json_encode(["status" => "erro", "mensagem" => "Erro ao carregar solicitações: " . $e->getMessage()]);
    }
    exit;
}

// Criar solicitação ou atualizar status (aprovar/recusar)
if ($method === 'POST') {
    $data = json_decode(file_get_contents('php://input'), true) ?? $_POST;
    $acao = $data['acao'] ?? '';

    if ($acao === 'atualizar_status' || $acao === 'aprovar' || $acao === 'recusar' || isset($data['status'])) {
        $id     = $data['id'] ?? null;
        $status = $data['status'] ?? ($acao === 'aprovar' ? 'aprovado' : 'recusado');

        if (!$id) {
            http_response_code(400);
            echo json_encode(["status" => "erro", "mensagem" => "ID da solicitação não informado."]);
            exit;
        }

        try {
            $stmt = $pdo->prepare("UPDATE solicitacoes SET status = ? WHERE id = ?");
            $stmt->execute([$status, $id]);
            echo json_encode(["status" => "ok", "mensagem" => "Status atualizado com sucesso!"]);
        } catch (PDOException $e) {
            http_response_code(500);
            echo json_encode(["status" => "erro", "mensagem" => $e->getMessage()]);
        }
        exit;
    }

    // Dados enviados pelo formulário do funcionário
    $usuarioId       = $data['funcionario_id'] ?? $data['usuario_id'] ?? null;
    $funcionarioNome = trim($data['funcionario_nome'] ?? '');
    $epiNome         = trim($data['epi_nome'] ?? '');
    $motivo          = trim($data['motivo'] ?? 'Solicitação de EPI');
    $justificativa   = trim($data['justificativa'] ?? '');

    if (!$usuarioId || $epiNome === '') {
        http_response_code(400);
        echo json_encode(["status" => "erro", "mensagem" => "Selecione um EPI válido para solicitar."]);
        exit;
    }

    // Busca o ID do EPI caso a tabela use epi_id
    $epiId = null;
    if (in_array('epi_id', $colunas)) {
        $stmtEpi = $pdo->prepare("SELECT id FROM epis WHERE nome = ? LIMIT 1");
        $stmtEpi->execute([$epiNome]);
        $epiEncontrado = $stmtEpi->fetch();
        $epiId = $epiEncontrado ? (int)$epiEncontrado['id'] : null;
    }

    // Monta o INSERT apenas com as colunas que existem na tabela
    $campos  = [$colUsuario];
    $valores = [$usuarioId];

    if (in_array('funcionario_nome', $colunas)) {
        $campos[]  = 'funcionario_nome';
        $valores[] = $funcionarioNome;
    }
    if (in_array('epi_id', $colunas) && $epiId !== null) {
        $campos[]  = 'epi_id';
        $valores[] = $epiId;
    }
    if (in_array('epi_nome', $colunas)) {
        $campos[]  = 'epi_nome';
        $valores[] = $epiNome;
    }
    if (in_array('motivo', $colunas)) {
        $campos[]  = 'motivo';
        $valores[] = (!in_array('justificativa', $colunas) && $justificativa !== '')
            ? "$motivo ($justificativa)"
            : $motivo;
    }
    if (in_array('justificativa', $colunas)) {
        $campos[]  = 'justificativa';
        $valores[] = $justificativa;
    }
    if (in_array('status', $colunas)) {
        $campos[]  = 'status';
        $valores[] = 'pendente';
    }

    $placeholders = implode(', ', array_fill(0, count($campos), '?'));
    $listaCampos  = implode(', ', $campos);

    try {
        $stmt = $pdo->prepare("INSERT INTO solicitacoes ($listaCampos) VALUES ($placeholders)");
        $stmt->execute($valores);

        echo json_encode([
            "status"   => "ok",
            "mensagem" => "Solicitação enviada com sucesso!"
        ]);
    } catch (PDOException $e) {
        http_response_code(500);
        echo json_encode([
            "status"   => "erro",
            "mensagem" => "Erro ao gravar solicitação: " . $e->getMessage()
        ]);
    }
    exit;
}
?>