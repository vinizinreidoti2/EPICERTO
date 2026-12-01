<?php
header('Content-Type: application/json; charset=utf-8');
require 'db.php';

$method = $_SERVER['REQUEST_METHOD'];

if ($method === 'GET') {
    $usuarioId = isset($_GET['usuario_id']) ? (int)$_GET['usuario_id'] : 0;

    if ($usuarioId <= 0) {
        http_response_code(400);
        echo json_encode(["status" => "erro", "mensagem" => "ID de usuário inválido."]);
        exit;
    }

    try {
        $stmt = $pdo->prepare("SELECT termo_aceito, data_aceite_termo FROM usuarios WHERE id = ?");
        $stmt->execute([$usuarioId]);
        $user = $stmt->fetch();

        echo json_encode([
            "status" => "ok",
            "termo_aceito" => $user ? (int)$user['termo_aceito'] : 0,
            "data_aceite_termo" => $user['data_aceite_termo'] ?? null
        ]);
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(["status" => "erro", "mensagem" => $e->getMessage()]);
    }
    exit;
}

if ($method === 'POST') {
    $data = json_decode(file_get_contents('php://input'), true);
    $usuarioId = isset($data['usuario_id']) ? (int)$data['usuario_id'] : 0;

    if ($usuarioId <= 0) {
        http_response_code(400);
        echo json_encode(["status" => "erro", "mensagem" => "ID de usuário inválido."]);
        exit;
    }

    $ip = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';

    try {
        $stmt = $pdo->prepare("
            UPDATE usuarios 
            SET termo_aceito = 1, 
                data_aceite_termo = NOW(), 
                ip_aceite = ? 
            WHERE id = ?
        ");
        $stmt->execute([$ip, $usuarioId]);

        echo json_encode([
            "status" => "ok",
            "mensagem" => "Termo NR-6 assinado com sucesso."
        ]);
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(["status" => "erro", "mensagem" => $e->getMessage()]);
    }
    exit;
}
?>