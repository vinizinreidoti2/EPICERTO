<?php
header('Content-Type: application/json; charset=utf-8');
require 'db.php';

$raw  = file_get_contents('php://input');
$json = json_decode($raw, true);
$data = is_array($json) && !empty($json) ? $json : $_POST;

$identificador = trim($data['identificador'] ?? $data['email'] ?? $data['matricula'] ?? $data['usuario'] ?? $data['login'] ?? '');
$senha         = (string)($data['senha'] ?? $data['password'] ?? '');
$perfilEnviado = strtolower(trim($data['perfil'] ?? $data['tipo'] ?? ''));

if ($identificador === '' || $senha === '') {
    http_response_code(400);
    echo json_encode(["status" => "erro", "mensagem" => "Preencha usuário e senha."]);
    exit;
}

$stmt = $pdo->prepare("SELECT * FROM usuarios WHERE email = ? OR matricula = ? LIMIT 1");
$stmt->execute([$identificador, $identificador]);
$usuario = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$usuario) {
    http_response_code(401);
    echo json_encode(["status" => "erro", "mensagem" => "Usuário não encontrado."]);
    exit;
}

$senhaBanco = (string)($usuario['senha'] ?? '');
$senhaValida = password_verify($senha, $senhaBanco) || hash_equals($senhaBanco, $senha);

if (!$senhaValida) {
    http_response_code(401);
    echo json_encode(["status" => "erro", "mensagem" => "Senha incorreta."]);
    exit;
}

$perfilLower = strtolower(trim($usuario['perfil'] ?? 'funcionario'));

if ($perfilEnviado !== '' && $perfilLower !== $perfilEnviado) {
    http_response_code(401);
    echo json_encode(["status" => "erro", "mensagem" => "Perfil incorreto. Selecione a aba correta."]);
    exit;
}

unset($usuario['senha']);
$usuario['perfil'] = $perfilLower;
$usuario['tipo']   = $perfilLower;

echo json_encode([
    "status"          => "ok",
    "sucesso"         => true,
    "perfil"          => $perfilLower,
    "tipo"            => $perfilLower,
    "usuario"         => $usuario,
    "primeiro_acesso" => 0,
    "termo_aceito"    => 1
]);
?>