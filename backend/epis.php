<?php
header('Content-Type: application/json; charset=utf-8');
require 'db.php';

$method  = $_SERVER['REQUEST_METHOD'];
$colunas = $pdo->query("SHOW COLUMNS FROM epis")->fetchAll(PDO::FETCH_COLUMN);

$raw  = file_get_contents('php://input');
$json = json_decode($raw, true);
$data = array_merge($_GET, $_POST, is_array($json) ? $json : []);

if ($method === 'GET' && empty($data['id']) && empty($data['epi_id']) && empty($data['acao'])) {
    $stmt = $pdo->query("SELECT * FROM epis ORDER BY nome ASC");
    $lista = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $hoje = date('Y-m-d');
    $referer = $_SERVER['HTTP_REFERER'] ?? '';
    $isTelaFuncionario = isset($data['somente_ativos'])
        || isset($data['ativos'])
        || isset($data['disponiveis'])
        || (isset($data['perfil']) && strtolower($data['perfil']) !== 'gestor')
        || ($referer !== '' && stripos($referer, 'dashboard') === false);
    $saida = [];
    foreach ($lista as $item) {
        $caVal = $item['numero_ca'] ?? $item['ca'] ?? '-';
        $item['numero_ca'] = $caVal;
        $item['ca'] = $caVal;

        $isAtivo = true;
        if (isset($item['ativo'])) {
            $isAtivo = ((int)$item['ativo'] === 1 || strtolower((string)$item['ativo']) === 'ativo');
        } elseif (isset($item['visibilidade'])) {
            $isAtivo = (strtolower((string)$item['visibilidade']) === 'ativo' || (string)$item['visibilidade'] === '1');
        } elseif (isset($item['status'])) {
            $isAtivo = (strtolower((string)$item['status']) === 'ativo' || (string)$item['status'] === '1');
        }

        $validade = $item['validade_ca'] ?? null;
        $caVencido = (!empty($validade) && $validade < $hoje);
        $qtd = (int)($item['quantidade'] ?? 0);

        $item['ativo']        = $isAtivo ? 1 : 0;
        $item['visibilidade'] = $isAtivo ? 'ativo' : 'inativo';
        $item['status']       = $isAtivo ? 'ativo' : 'inativo';
        $item['ca_vencido']   = $caVencido;
        $item['disponivel']   = ($isAtivo && !$caVencido && $qtd > 0);

        // Na tela do funcionário, oculta EPIs inativos, sem estoque ou com CA vencido
        if ($isTelaFuncionario && (!$isAtivo || $caVencido || $qtd <= 0)) {
            continue;
        }

        $saida[] = $item;
    }

    echo json_encode($saida);
    exit;
}

$acao = strtolower(trim($data['acao'] ?? $data['action'] ?? ''));
$id   = $data['id'] ?? $data['epi_id'] ?? $data['id_epi'] ?? $data['codigo'] ?? null;

try {
    // 1. Ajuste rápido de estoque (-1 / +1)
    if ($id && ($acao === 'estoque' || $acao === 'ajustar' || isset($data['delta']))) {
        $delta = (int)($data['delta'] ?? $data['quantidade'] ?? 0);
        $pdo->prepare("UPDATE epis SET quantidade = GREATEST(0, quantidade + ?) WHERE id = ?")->execute([$delta, $id]);
        echo json_encode(["status" => "ok", "sucesso" => true]);
        exit;
    }

    // 2. Editar CA
    if ($id && ($acao === 'editar_ca' || $acao === 'editar' || isset($data['numero_ca']) || isset($data['ca']))) {
        $novoCa = trim($data['numero_ca'] ?? $data['ca'] ?? '');
        $novaValidade = $data['validade_ca'] ?? '';
        $sets = [];
        $vals = [];
        if (in_array('numero_ca', $colunas)) { $sets[] = "numero_ca = ?"; $vals[] = $novoCa; }
        if (in_array('ca', $colunas))        { $sets[] = "ca = ?";        $vals[] = $novoCa; }
        if ($novaValidade !== '')            { $sets[] = "validade_ca = ?"; $vals[] = $novaValidade; }
        if (!empty($sets)) {
            $vals[] = $id;
            $pdo->prepare("UPDATE epis SET " . implode(', ', $sets) . " WHERE id = ?")->execute($vals);
        }
        echo json_encode(["status" => "ok", "sucesso" => true]);
        exit;
    }

    // 3. Alternar Visibilidade (Ativar / Inativar)
    if ($id && empty($data['nome'])) {
        $stmtAtual = $pdo->prepare("SELECT * FROM epis WHERE id = ? LIMIT 1");
        $stmtAtual->execute([$id]);
        $atual = $stmtAtual->fetch(PDO::FETCH_ASSOC);

        if ($atual) {
            $atualAtivo = ((int)($atual['ativo'] ?? 1) === 1) && (strtolower((string)($atual['visibilidade'] ?? 'ativo')) !== 'inativo');
            $novoAtivo  = $atualAtivo ? 0 : 1;
            $novoTexto  = $novoAtivo ? 'ativo' : 'inativo';

            $sets = [];
            $vals = [];
            if (in_array('visibilidade', $colunas)) { $sets[] = "visibilidade = ?"; $vals[] = $novoTexto; }
            if (in_array('status', $colunas))       { $sets[] = "status = ?";       $vals[] = $novoTexto; }
            if (in_array('ativo', $colunas))        { $sets[] = "ativo = ?";        $vals[] = $novoAtivo; }

            $vals[] = $id;
            $pdo->prepare("UPDATE epis SET " . implode(', ', $sets) . " WHERE id = ?")->execute($vals);

            echo json_encode(["status" => "ok", "sucesso" => true, "visibilidade" => $novoTexto, "ativo" => $novoAtivo]);
            exit;
        }
    }

    // 4. Cadastrar Novo EPI
    $nome = trim($data['nome'] ?? '');
    if ($nome === '') {
        http_response_code(400);
        echo json_encode(["status" => "erro", "mensagem" => "Nome do EPI não informado."]);
        exit;
    }

    $ca       = trim($data['numero_ca'] ?? $data['ca'] ?? '');
    $validade = $data['validade_ca'] ?? date('Y-m-d', strtotime('+2 years'));
    $qtd      = (int)($data['quantidade'] ?? 0);
    $minimo   = (int)($data['estoque_minimo'] ?? 5);

    $campos = ['nome', 'validade_ca', 'quantidade', 'estoque_minimo'];
    $vals   = [$nome, $validade, $qtd, $minimo];
    if (in_array('numero_ca', $colunas))    { $campos[] = 'numero_ca';    $vals[] = $ca; }
    if (in_array('ca', $colunas))           { $campos[] = 'ca';           $vals[] = $ca; }
    if (in_array('visibilidade', $colunas)) { $campos[] = 'visibilidade'; $vals[] = 'ativo'; }
    if (in_array('status', $colunas))       { $campos[] = 'status';       $vals[] = 'ativo'; }
    if (in_array('ativo', $colunas))        { $campos[] = 'ativo';        $vals[] = 1; }

    $ph = implode(', ', array_fill(0, count($campos), '?'));
    $pdo->prepare("INSERT INTO epis (" . implode(', ', $campos) . ") VALUES ($ph)")->execute($vals);
    echo json_encode(["status" => "ok", "sucesso" => true]);
} catch (PDOException $e) {
    http_response_code(500);
    echo json_encode(["status" => "erro", "mensagem" => $e->getMessage()]);
}
?>