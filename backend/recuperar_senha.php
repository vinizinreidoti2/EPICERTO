<?php
header('Content-Type: application/json; charset=utf-8');
require 'db.php';

$method  = $_SERVER['REQUEST_METHOD'];
$colunas = $pdo->query("SHOW COLUMNS FROM chamados_senha")->fetchAll(PDO::FETCH_COLUMN);

// 1. LISTAR CHAMADOS PARA O PAINEL DO GESTOR (GET)
if ($method === 'GET') {
    try {
        $statusFiltro = $_GET['status'] ?? 'pendente';

        $colData = 'NOW()';
        foreach (['data_solicitacao', 'criado_em', 'data_criacao', 'created_at'] as $cand) {
            if (in_array($cand, $colunas)) {
                $colData = "c.$cand";
                break;
            }
        }

        $colUserId = in_array('usuario_id', $colunas)
            ? "COALESCE(c.usuario_id, u.id) AS usuario_id"
            : "u.id AS usuario_id";

        $stmt = $pdo->prepare("
            SELECT c.*, {$colUserId}, {$colData} AS data_solicitacao
            FROM chamados_senha c
            LEFT JOIN usuarios u ON (c.identificador = u.email OR c.identificador = u.matricula)
            WHERE c.status = ?
            ORDER BY c.id DESC
        ");
        $stmt->execute([$statusFiltro]);

        echo json_encode($stmt->fetchAll());
    } catch (PDOException $e) {
        http_response_code(500);
        echo json_encode(["status" => "erro", "mensagem" => $e->getMessage()]);
    }
    exit;
}

if ($method !== 'POST') {
    http_response_code(405);
    echo json_encode(["status" => "erro", "mensagem" => "Método não permitido."]);
    exit;
}

$data = json_decode(file_get_contents('php://input'), true) ?? $_POST;
$acao = $data['acao'] ?? '';

// 2. APROVAR RESET DE SENHA PELO GESTOR -> STATUS: 'aprovado'
if ($acao === 'resetar' || $acao === 'aprovar') {
    $chamadoId = $data['chamado_id'] ?? null;
    $usuarioId = $data['usuario_id'] ?? null;

    if (!$chamadoId) {
        http_response_code(400);
        echo json_encode(["status" => "erro", "mensagem" => "ID do chamado não informado."]);
        exit;
    }

    try {
        $algoritmo = defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_BCRYPT;
        $senhaPadraoHash = password_hash('123456', $algoritmo);

        $stmtChamado = $pdo->prepare("SELECT identificador FROM chamados_senha WHERE id = ? LIMIT 1");
        $stmtChamado->execute([$chamadoId]);
        $chamado = $stmtChamado->fetch();

        if (!empty($usuarioId) && is_numeric($usuarioId)) {
            $stmtUpd = $pdo->prepare("UPDATE usuarios SET senha = ?, primeiro_acesso = 1 WHERE id = ?");
            $stmtUpd->execute([$senhaPadraoHash, $usuarioId]);
        } elseif ($chamado) {
            $stmtUpd = $pdo->prepare("UPDATE usuarios SET senha = ?, primeiro_acesso = 1 WHERE email = ? OR matricula = ?");
            $stmtUpd->execute([$senhaPadraoHash, $chamado['identificador'], $chamado['identificador']]);
        }

        $stmtStatus = $pdo->prepare("UPDATE chamados_senha SET status = 'aprovado' WHERE id = ?");
        $stmtStatus->execute([$chamadoId]);

        echo json_encode(["status" => "ok", "sucesso" => true, "mensagem" => "Senha redefinida para 123456!"]);
    } catch (PDOException $e) {
        http_response_code(500);
        echo json_encode(["status" => "erro", "mensagem" => "Erro ao aprovar reset: " . $e->getMessage()]);
    }
    exit;
}

// 3. NEGAR SOLICITAÇÃO DE RESET PELO GESTOR -> STATUS: 'negado'
if ($acao === 'negar' || $acao === 'excluir') {
    $chamadoId = $data['chamado_id'] ?? null;

    if (!$chamadoId) {
        http_response_code(400);
        echo json_encode(["status" => "erro", "mensagem" => "ID do chamado não informado."]);
        exit;
    }

    try {
        $stmtStatus = $pdo->prepare("UPDATE chamados_senha SET status = 'negado' WHERE id = ?");
        $stmtStatus->execute([$chamadoId]);

        echo json_encode(["status" => "ok", "sucesso" => true, "mensagem" => "Solicitação negada."]);
    } catch (PDOException $e) {
        http_response_code(500);
        echo json_encode(["status" => "erro", "mensagem" => "Erro ao negar solicitação: " . $e->getMessage()]);
    }
    exit;
}

// 4. ABRIR NOVO CHAMADO NA TELA DE LOGIN -> STATUS: 'pendente'
$identificador = trim($data['identificador'] ?? $data['email'] ?? $data['matricula'] ?? '');
$observacao    = trim($data['observacao'] ?? $data['motivo'] ?? '');

if ($identificador === '') {
    http_response_code(400);
    echo json_encode(["status" => "erro", "mensagem" => "Informe seu e-mail corporativo ou matrícula."]);
    exit;
}

try {
    $stmtUser = $pdo->prepare("SELECT id, nome, setor FROM usuarios WHERE email = ? OR matricula = ? LIMIT 1");
    $stmtUser->execute([$identificador, $identificador]);
    $usuario = $stmtUser->fetch();

    $usuarioId   = $usuario['id'] ?? null;
    $usuarioNome = $usuario['nome'] ?? $identificador;
    $setor       = $usuario['setor'] ?? 'Não informado';

    // Monta o INSERT apenas com as colunas que existem na tabela chamados_senha
    $campos  = ['identificador', 'status'];
    $valores = [$identificador, 'pendente'];

    if (in_array('usuario_id', $colunas)) {
        $campos[]  = 'usuario_id';
        $valores[] = $usuarioId;
    }
    if (in_array('usuario_nome', $colunas)) {
        $campos[]  = 'usuario_nome';
        $valores[] = $usuarioNome;
    }
    if (in_array('setor', $colunas)) {
        $campos[]  = 'setor';
        $valores[] = $setor;
    }
    if (in_array('observacao', $colunas)) {
        $campos[]  = 'observacao';
        $valores[] = $observacao;
    } elseif (in_array('motivo', $colunas)) {
        $campos[]  = 'motivo';
        $valores[] = $observacao;
    }

    $placeholders = implode(', ', array_fill(0, count($campos), '?'));
    $listaCampos  = implode(', ', $campos);

    $stmt = $pdo->prepare("INSERT INTO chamados_senha ($listaCampos) VALUES ($placeholders)");
    $stmt->execute($valores);

    $idInserido = $pdo->lastInsertId();
    $protocolo  = '#' . str_pad($idInserido, 4, '0', STR_PAD_LEFT);

    echo json_encode([
        "status"       => "ok",
        "sucesso"      => true,
        "protocolo"    => $protocolo,
        "id"           => $idInserido,
        "nome"         => $usuarioNome,
        "usuario_nome" => $usuarioNome,
        "mensagem"     => "Chamado enviado ao TI com sucesso!"
    ]);
} catch (PDOException $e) {
    http_response_code(500);
    echo json_encode(["status" => "erro", "mensagem" => "Erro ao registrar chamado: " . $e->getMessage()]);
}
?>