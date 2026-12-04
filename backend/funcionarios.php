<?php
header('Content-Type: application/json; charset=utf-8');
require 'db.php';

$method = $_SERVER['REQUEST_METHOD'];
$colunas = $pdo->query("SHOW COLUMNS FROM usuarios")->fetchAll(PDO::FETCH_COLUMN);

if ($method === 'GET') {
    try {
        $stmt = $pdo->query("SELECT * FROM usuarios ORDER BY nome ASC");
        $lista = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($lista as &$u) {
            unset($u['senha']);
            $u['perfil'] = strtolower($u['perfil'] ?? 'funcionario');
            $u['tipo']   = $u['perfil'];
        }
        echo json_encode($lista);
    } catch (PDOException $e) {
        http_response_code(500);
        echo json_encode(["status" => "erro", "mensagem" => $e->getMessage()]);
    }
    exit;
}

if ($method === 'POST' || $method === 'DELETE') {
    $raw  = file_get_contents('php://input');
    $json = json_decode($raw, true);
    $data = array_merge($_GET, $_POST, is_array($json) ? $json : []);

    $acao = strtolower(trim($data['acao'] ?? $data['action'] ?? ''));
    $id   = (int)($data['id'] ?? $data['usuario_id'] ?? $data['funcionario_id'] ?? 0);

    // 1. EXCLUSÃO DEFINITIVA DE USUÁRIO E LOGIN
    if (($method === 'DELETE' || $acao === 'excluir' || $acao === 'deletar') && $id > 0) {
        try {
            $pdo->exec("SET FOREIGN_KEY_CHECKS = 0");

            // Remove solicitações pendentes vinculadas ao usuário
            $pdo->prepare("DELETE FROM solicitacoes WHERE funcionario_id = ? AND LOWER(status) = 'pendente'")->execute([$id]);

            // Apaga definitivamente o usuário e o login do banco de dados
            $stmt = $pdo->prepare("DELETE FROM usuarios WHERE id = ?");
            $stmt->execute([$id]);

            $pdo->exec("SET FOREIGN_KEY_CHECKS = 1");

            if ($stmt->rowCount() > 0) {
                echo json_encode(["status" => "ok", "sucesso" => true]);
            } else {
                http_response_code(404);
                echo json_encode(["status" => "erro", "mensagem" => "Usuário não encontrado no banco."]);
            }
        } catch (Throwable $e) {
            $pdo->exec("SET FOREIGN_KEY_CHECKS = 1");
            http_response_code(500);
            echo json_encode(["status" => "erro", "mensagem" => $e->getMessage()]);
        }
        exit;
    }

    // 2. CADASTRO DE NOVO USUÁRIO
    $nome      = trim($data['nome'] ?? '');
    $matricula = trim($data['matricula'] ?? '');
    $email     = trim($data['email'] ?? '');
    $setor     = trim($data['setor'] ?? 'Operacional');
    $perfil    = strtolower(trim($data['perfil'] ?? $data['tipo'] ?? 'funcionario'));
    $senhaRaw  = $data['senha'] ?? '123456';

    if ($nome === '' || $matricula === '' || $email === '') {
        http_response_code(400);
        echo json_encode(["status" => "erro", "mensagem" => "Preencha Nome, Matrícula e E-mail."]);
        exit;
    }

    try {
        $stmtCheck = $pdo->prepare("SELECT id FROM usuarios WHERE email = ? OR matricula = ? LIMIT 1");
        $stmtCheck->execute([$email, $matricula]);
        if ($stmtCheck->fetch()) {
            http_response_code(409);
            echo json_encode(["status" => "erro", "mensagem" => "E-mail ou Matrícula já cadastrados no sistema."]);
            exit;
        }

        $senhaHash = password_hash($senhaRaw, PASSWORD_DEFAULT);

        $campos = ['nome', 'matricula', 'email', 'senha'];
        $valores = [$nome, $matricula, $email, $senhaHash];

        if (in_array('setor', $colunas)) {
            $campos[] = 'setor';
            $valores[] = $setor;
        }
        if (in_array('perfil', $colunas)) {
            $campos[] = 'perfil';
            $valores[] = $perfil;
        } elseif (in_array('tipo', $colunas)) {
            $campos[] = 'tipo';
            $valores[] = $perfil;
        }

        $placeholders = implode(', ', array_fill(0, count($campos), '?'));
        $sql = "INSERT INTO usuarios (" . implode(', ', $campos) . ") VALUES ($placeholders)";
        $stmtIns = $pdo->prepare($sql);
        $stmtIns->execute($valores);

        echo json_encode(["status" => "ok", "sucesso" => true, "id" => $pdo->lastInsertId()]);
    } catch (PDOException $e) {
        http_response_code(500);
        echo json_encode(["status" => "erro", "mensagem" => $e->getMessage()]);
    }
    exit;
}