<?php
header('Content-Type: application/json; charset=utf-8');
require 'db.php';

$raw  = file_get_contents('php://input');
$json = json_decode($raw, true);
$data = array_merge($_GET, $_POST, is_array($json) ? $json : []);

$id = (int)($data['funcionario_id'] ?? $data['usuario_id'] ?? $data['id'] ?? 0);

if ($id <= 0) {
    http_response_code(400);
    echo json_encode(["status" => "erro", "mensagem" => "ID do colaborador não informado."]);
    exit;
}

try {
    $stmtUser = $pdo->prepare("SELECT * FROM usuarios WHERE id = ? LIMIT 1");
    $stmtUser->execute([$id]);
    $usuario = $stmtUser->fetch(PDO::FETCH_ASSOC);

    if (!$usuario) {
        http_response_code(404);
        echo json_encode(["status" => "erro", "mensagem" => "Colaborador não encontrado."]);
        exit;
    }

    unset($usuario['senha']);

    $colRetiradas = $pdo->query("SHOW COLUMNS FROM retiradas")->fetchAll(PDO::FETCH_COLUMN);
    $colEpis      = $pdo->query("SHOW COLUMNS FROM epis")->fetchAll(PDO::FETCH_COLUMN);

    $colUsuario = in_array('funcionario_id', $colRetiradas) ? 'funcionario_id' : 'usuario_id';
    $campoCa    = in_array('numero_ca', $colEpis) ? 'e.numero_ca' : (in_array('ca', $colEpis) ? 'e.ca' : "'-'");

    $stmtRet = $pdo->prepare("
        SELECT r.*,
               e.nome AS nome_epi_db,
               $campoCa AS ca_epi_db
        FROM retiradas r
        LEFT JOIN epis e ON r.epi_id = e.id
        WHERE r.$colUsuario = ?
        ORDER BY r.id DESC
    ");
    $stmtRet->execute([$id]);
    $rows = $stmtRet->fetchAll(PDO::FETCH_ASSOC);

    $historico = [];
    foreach ($rows as $row) {
        $dataRaw  = $row['data_retirada'] ?? $row['data_hora'] ?? $row['criado_em'] ?? date('Y-m-d H:i:s');
        $dataFmt  = date('d/m/Y H:i', strtotime($dataRaw));
        $epiNome  = $row['nome_epi_db'] ?? $row['epi_nome'] ?? 'EPI';
        $caNum    = $row['ca_epi_db'] ?? $row['numero_ca'] ?? $row['ca'] ?? '-';
        $justif   = $row['justificativa'] ?? $row['motivo'] ?? 'Entrega de EPI';
        $origem   = $row['origem'] ?? $row['metodo'] ?? 'Painel / Solicitação';
        $authHash = $row['autenticacao'] ?? $row['hash'] ?? ('NR6-' . str_pad((string)$row['id'], 5, '0', STR_PAD_LEFT));

        $historico[] = array_merge($row, [
            'data_hora'     => $dataFmt,
            'data_retirada' => $dataFmt,
            'epi_nome'      => $epiNome,
            'equipamento'   => $epiNome,
            'numero_ca'     => $caNum,
            'ca'            => $caNum,
            'origem'        => $origem,
            'metodo'        => $origem,
            'justificativa' => $justif,
            'motivo'        => $justif,
            'autenticacao'  => $authHash
        ]);
    }

    $protocolo = 'NR6-' . date('Ymd') . '-' . str_pad((string)$id, 4, '0', STR_PAD_LEFT);
    $emissao   = date('d/m/Y H:i');
    $rfid      = $usuario['rfid'] ?? $usuario['cracha'] ?? ('RFID-' . ($usuario['matricula'] ?? $id));

    $usuario['rfid']      = $rfid;
    $usuario['cracha']    = $rfid;
    $usuario['protocolo'] = $protocolo;
    $usuario['emissao']   = $emissao;

    echo json_encode([
        "status"      => "ok",
        "sucesso"     => true,
        "protocolo"   => $protocolo,
        "emissao"     => $emissao,
        "usuario"     => $usuario,
        "colaborador" => $usuario,
        "retiradas"   => $historico,
        "historico"   => $historico,
        "entregas"    => $historico
    ]);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(["status" => "erro", "mensagem" => $e->getMessage()]);
}
?>