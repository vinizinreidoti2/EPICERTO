<?php
header('Content-Type: application/json; charset=utf-8');
require 'db.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(["status" => "erro", "mensagem" => "Método não permitido."]);
    exit;
}

$data = json_decode(file_get_contents('php://input'), true);

$usuarioId = $data['id'] ?? $data['usuario_id'] ?? null;
$novaSenha = trim($data['nova_senha'] ?? $data['novaSenha'] ?? $data['senha'] ?? '');

if (!$usuarioId || $novaSenha === '') {
    http_response_code(400);
    echo json_encode(["status" => "erro", "mensagem" => "Dados incompletos para alteração de senha."]);
    exit;
}

// Regras de senha forte
if (strlen($novaSenha) < 8) {
    http_response_code(400);
    echo json_encode(["status" => "erro", "mensagem" => "A senha deve ter no mínimo 8 caracteres."]);
    exit;
}
if (!preg_match('/[A-Z]/', $novaSenha)) {
    http_response_code(400);
    echo json_encode(["status" => "erro", "mensagem" => "A senha deve conter pelo menos 1 letra maiúscula."]);
    exit;
}
if (!preg_match('/[0-9]/', $novaSenha)) {
    http_response_code(400);
    echo json_encode(["status" => "erro", "mensagem" => "A senha deve conter pelo menos 1 número."]);
    exit;
}
if (!preg_match('/[\W_]/', $novaSenha)) {
    http_response_code(400);
    echo json_encode(["status" => "erro", "mensagem" => "A senha deve conter pelo menos 1 caractere especial (ex: @, #, !, $)."]);
    exit;
}

// Algoritmo Argon2id (com fallback seguro caso o PHP local não tenha libargon2)
$algoritmo = defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_BCRYPT;
$opcoes    = defined('PASSWORD_ARGON2ID')
    ? ['memory_cost' => 65536, 'time_cost' => 4, 'threads' => 2]
    : ['cost' => 12];

$senhaHash = password_hash($novaSenha, $algoritmo, $opcoes);

try {
    $stmt = $pdo->prepare("UPDATE usuarios SET senha = ?, primeiro_acesso = 0 WHERE id = ?");
    $stmt->execute([$senhaHash, $usuarioId]);

    echo json_encode([
        "status"   => "ok",
        "mensagem" => "Senha atualizada com criptografia Argon2id!"
    ]);
} catch (PDOException $e) {
    http_response_code(500);
    echo json_encode(["status" => "erro", "mensagem" => "Erro ao salvar nova senha: " . $e->getMessage()]);
}
?>