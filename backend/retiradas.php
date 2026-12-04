<?php
header('Content-Type: application/json; charset=utf-8');
require 'db.php';

$colunas = $pdo->query("SHOW COLUMNS FROM retiradas")->fetchAll(PDO::FETCH_COLUMN);
$colUsuario = in_array('funcionario_id', $colunas) ? 'funcionario_id' : 'usuario_id';

$funcId = trim($_GET['funcionario_id'] ?? $_GET['usuario_id'] ?? $_GET['colaborador'] ?? $_GET['id_funcionario'] ?? '');
$epiId  = trim($_GET['epi_id'] ?? $_GET['epi'] ?? $_GET['id_epi'] ?? '');

$where  = [];
$params = [];

if ($funcId !== '' && strtolower($funcId) !== 'todos' && $funcId !== '0') {
    if (is_numeric($funcId)) {
        $where[]  = "r.$colUsuario = ?";
        $params[] = (int)$funcId;
    } else {
        $where[]  = "(u.nome LIKE ? OR r.funcionario_nome LIKE ?)";
        $params[] = "%$funcId%";
        $params[] = "%$funcId%";
    }
}

if ($epiId !== '' && strtolower($epiId) !== 'todos' && $epiId !== '0') {
    if (is_numeric($epiId)) {
        $where[]  = "r.epi_id = ?";
        $params[] = (int)$epiId;
    } else {
        $where[]  = "(e.nome LIKE ? OR r.epi_nome LIKE ?)";
        $params[] = "%$epiId%";
        $params[] = "%$epiId%";
    }
}

$sql = "SELECT r.*, 
               COALESCE(u.nome, r.funcionario_nome, 'Colaborador') AS nome_colab,
               COALESCE(u.matricula, '') AS matricula_colab,
               COALESCE(e.nome, r.epi_nome, 'EPI') AS nome_equipamento,
               COALESCE(e.numero_ca, e.ca, r.ca, '-') AS ca_equipamento
        FROM retiradas r
        LEFT JOIN usuarios u ON r.$colUsuario = u.id
        LEFT JOIN epis e ON r.epi_id = e.id";

if (!empty($where)) {
    $sql .= " WHERE " . implode(" AND ", $where);
}

$sql .= " ORDER BY r.id DESC";

try {
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $resultado = [];
    foreach ($rows as $row) {
        $dataRaw   = $row['data_retirada'] ?? $row['data_hora'] ?? $row['criado_em'] ?? date('Y-m-d H:i:s');
        $dataFormatada = date('d/m/Y H:i', strtotime($dataRaw));
        $justif    = $row['justificativa'] ?? $row['motivo'] ?? 'Entrega de EPI';
        $funcTexto = $row['matricula_colab'] ? "{$row['nome_colab']} ({$row['matricula_colab']})" : $row['nome_colab'];

        $resultado[] = array_merge($row, [
            'data_hora'        => $dataFormatada,
            'data_retirada'    => $dataFormatada,
            'funcionario_nome' => $funcTexto,
            'funcionario'      => $funcTexto,
            'epi_nome'         => $row['nome_equipamento'],
            'epi_retirado'     => $row['nome_equipamento'],
            'justificativa'    => $justif,
            'motivo'           => $justif,
            'ca'               => $row['ca_equipamento']
        ]);
    }

    echo json_encode($resultado);
} catch (PDOException $e) {
    http_response_code(500);
    echo json_encode(["status" => "erro", "mensagem" => $e->getMessage()]);
}
?>