<?php
/**
 * Gemtrove - Service Extras and Requirements API
 */

require_once __DIR__ . '/bootstrap.php';
set_cors_headers(['GET', 'POST', 'OPTIONS']);

$action = $_GET['action'] ?? $_POST['action'] ?? 'get';

if ($action === 'get') {
    $product_id = (int)($_GET['product_id'] ?? 0);
    $pdo = get_pdo();

    $stmt = $pdo->prepare("SELECT * FROM service_extras WHERE product_id = ? ORDER BY extra_id ASC");
    $stmt->execute([$product_id]);
    $extras = $stmt->fetchAll();

    $stmt = $pdo->prepare("SELECT * FROM service_requirements WHERE product_id = ? ORDER BY sort_order ASC");
    $stmt->execute([$product_id]);
    $requirements = $stmt->fetchAll();

    json_ok(['extras' => $extras, 'requirements' => $requirements]);
}

if ($action === 'save_extras') {
    $user = require_auth();
    $input = get_json_input();
    $product_id = (int)($input['product_id'] ?? 0);
    $extras = $input['extras'] ?? [];

    $pdo = get_pdo();
    $stmt = $pdo->prepare("SELECT shop_id FROM products WHERE product_id = ?");
    $stmt->execute([$product_id]);
    $p = $stmt->fetch();
    if (!$p) json_error('Product not found', 404);
    require_shop_access($p['shop_id']);

    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare("DELETE FROM service_extras WHERE product_id = ?");
        $stmt->execute([$product_id]);

        $ins = $pdo->prepare("INSERT INTO service_extras (product_id, title, description, extra_price, extra_days) VALUES (?, ?, ?, ?, ?)");
        foreach ($extras as $ex) {
            $title = trim($ex['title'] ?? '');
            if (!$title) continue;
            $ins->execute([
                $product_id,
                $title,
                trim($ex['description'] ?? ''),
                (float)($ex['extra_price'] ?? 0),
                (int)($ex['extra_days'] ?? 0)
            ]);
        }
        $pdo->commit();
        json_ok(['message' => 'Service extras saved successfully']);
    } catch (Exception $e) {
        $pdo->rollBack();
        json_error('Failed to save extras: ' . $e->getMessage());
    }
}

if ($action === 'save_requirements') {
    $user = require_auth();
    $input = get_json_input();
    $product_id = (int)($input['product_id'] ?? 0);
    $reqs = $input['requirements'] ?? [];

    $pdo = get_pdo();
    $stmt = $pdo->prepare("SELECT shop_id FROM products WHERE product_id = ?");
    $stmt->execute([$product_id]);
    $p = $stmt->fetch();
    if (!$p) json_error('Product not found', 404);
    require_shop_access($p['shop_id']);

    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare("DELETE FROM service_requirements WHERE product_id = ?");
        $stmt->execute([$product_id]);

        $ins = $pdo->prepare("INSERT INTO service_requirements (product_id, question, type, is_required, sort_order) VALUES (?, ?, ?, ?, ?)");
        $order = 1;
        foreach ($reqs as $rq) {
            $question = trim($rq['question'] ?? '');
            if (!$question) continue;
            $ins->execute([
                $product_id,
                $question,
                trim($rq['type'] ?? 'text'),
                ($rq['is_required'] ?? true) ? 1 : 0,
                $order++
            ]);
        }
        $pdo->commit();
        json_ok(['message' => 'Service requirements saved successfully']);
    } catch (Exception $e) {
        $pdo->rollBack();
        json_error('Failed to save requirements: ' . $e->getMessage());
    }
}

json_error('Invalid action', 400);
