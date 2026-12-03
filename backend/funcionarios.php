<?php
header('Content-Type: application/json; charset=utf-8');
require 'db.php';

$method = $_SERVER['REQUEST_METHOD'];

// Listar todos os utilizadores cadastrados
if ($method === 'GET') {
    try {
        $stmt = $pdo->query("
            SELECT id, nome, matricula, email, perfil, setor, cracha_rfid, primeiro_acesso, termo_aceito, criado_em 
            FROM usuarios 
            ORDER BY nome ASC
        ");
        echo json_encode($stmt->fetchAll());
    } catch (PDOException $e) {
        http_response_code(500);
        echo json_encode(["status" => "erro", "mensagem" => $e->getMessage()]);
    }
    exit;
}

// Cadastrar novo utilizador (ou ações administrativas)
if ($method === 'POST') {
    $data = json_decode(file_get_contents('php://input'), true);
    $acao = $data['acao'] ?? 'cadastrar';

    if ($acao === 'resetar_senha') {
        $novaSenha = password_hash('123456', PASSWORD_DEFAULT);
        $stmt = $pdo->prepare("UPDATE usuarios SET senha = ?, primeiro_acesso = 1 WHERE id = ?");
        $stmt->execute([$novaSenha, $data['id']]);
        echo json_encode(["status" => "ok", "mensagem" => "Senha redefinida para 123456."]);
        exit;
    }

    $nome       = trim($data['nome'] ?? '');
    $matricula  = trim($data['matricula'] ?? '');
    $email      = trim($data['email'] ?? '');
    $setor      = trim($data['setor'] ?? 'Operacional');
    $perfil     = trim($data['perfil'] ?? 'funcionario');
    $senhaPura  = trim($data['senha'] ?? '123456');
    $crachaRfid = trim($data['cracha_rfid'] ?? $data['rfid'] ?? '');

    if ($nome === '' || $matricula === '' || $email === '') {
        http_response_code(400);
        echo json_encode(["status" => "erro", "mensagem" => "Preencha nome, matrícula e e-mail."]);
        exit;
    }

    if ($crachaRfid === '') {
        $crachaRfid = 'RFID-' . strtoupper(substr(md5($matricula . time()), 0, 6));
    }

    $senhaHash = password_hash($senhaPura !== '' ? $senhaPura : '123456', PASSWORD_DEFAULT);

    try {
        $stmt = $pdo->prepare("
            INSERT INTO usuarios (nome, matricula, email, senha, perfil, setor, cracha_rfid, primeiro_acesso, termo_aceito)
            VALUES (?, ?, ?, ?, ?, ?, ?, 1, 0)
        ");
        $stmt->execute([
            $nome,
            $matricula,
            $email,
            $senhaHash,
            $perfil,
            $setor,
            $crachaRfid
        ]);

        echo json_encode([
            "status"   => "ok",
            "mensagem" => "Utilizador cadastrado com sucesso! No primeiro login será exigida a troca de senha."
        ]);
    } catch (PDOException $e) {
        http_response_code(400);
        $msg = ($e->getCode() == 23000)
            ? "Já existe um utilizador com essa matrícula ou e-mail."
            : "Erro ao cadastrar utilizador: " . $e->getMessage();
        echo json_encode(["status" => "erro", "mensagem" => $msg]);
    }
    exit;
}
?>