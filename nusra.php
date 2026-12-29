<?php
session_start();

// ================== DATABASE CONNECTION ==================
$host = "localhost";
$user = "root";
$pass = "";
$db   = "bakery_db";

try {
    $pdo = new PDO("mysql:host=$host;dbname=$db;charset=utf8mb4", $user, $pass);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
} catch (PDOException $e) {
    die("Database connection failed: " . $e->getMessage());
}

// ================== HELPER FUNCTIONS ==================
function isLoggedIn() {
    return isset($_SESSION['user_id']);
}

function isAdmin() {
    return isset($_SESSION['role']) && $_SESSION['role'] === 'admin';
}

function redirect($page) {
    header("Location: ?page=$page");
    exit;
}

function setFlash($type, $message) {
    $_SESSION['flash'] = ['type' => $type, 'message' => $message];
}

function showFlash() {
    if (isset($_SESSION['flash'])) {
        $f = $_SESSION['flash'];
        echo "<div class='alert alert-{$f['type']} alert-dismissible fade show' role='alert'>
                {$f['message']}
                <button type='button' class='btn-close' data-bs-dismiss='alert'></button>
              </div>";
        unset($_SESSION['flash']);
    }
}

// CSRF Protection
function generateCsrf() {
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function verifyCsrf($token) {
    return isset($_SESSION['csrf_token']) && hash_equals($_SESSION['csrf_token'], $token);
}

// ================== HANDLE ACTIONS ==================
$action = $_POST['action'] ?? '';
$page   = $_GET['page'] ?? 'home';

// ----- Login -----
if ($action === 'login') {
    if (!verifyCsrf($_POST['csrf_token'] ?? '')) {
        setFlash('danger', 'Invalid request');
        redirect('login');
    }

    $email = trim($_POST['email']);
    $password = $_POST['password'];

    $stmt = $pdo->prepare("SELECT * FROM users WHERE email = ?");
    $stmt->execute([$email]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($user && password_verify($password, $user['password'])) {
        $_SESSION['user_id'] = $user['id'];
        $_SESSION['name']    = $user['name'];
        $_SESSION['role']    = $user['role'];
        setFlash('success', 'Welcome back, ' . $user['name']);
        redirect($user['role'] === 'admin' ? 'admin_dashboard' : 'home');
    } else {
        setFlash('danger', 'Invalid email or password');
        redirect('login');
    }
}

// ----- Register -----
if ($action === 'register') {
    if (!verifyCsrf($_POST['csrf_token'] ?? '')) {
        setFlash('danger', 'Invalid request');
        redirect('register');
    }

    $name     = trim($_POST['name']);
    $email    = trim($_POST['email']);
    $password = password_hash($_POST['password'], PASSWORD_DEFAULT);
    $phone    = trim($_POST['phone']);

    try {
        $stmt = $pdo->prepare("INSERT INTO users (name, email, password, phone) VALUES (?, ?, ?, ?)");
        $stmt->execute([$name, $email, $password, $phone]);
        setFlash('success', 'Registration successful! Please login.');
        redirect('login');
    } catch (Exception $e) {
        setFlash('danger', 'Email already exists');
        redirect('register');
    }
}

// ----- Logout -----
if ($page === 'logout') {
    session_destroy();
    header("Location: ?page=home");
    exit;
}

// ----- Add to Cart -----
if ($action === 'add_to_cart') {
    if (!verifyCsrf($_POST['csrf_token'] ?? '')) {
        setFlash('danger', 'Invalid request');
        redirect('home');
    }

    $product_id = (int)$_POST['product_id'];
    $qty        = max(1, (int)$_POST['quantity']);

    $stmt = $pdo->prepare("SELECT * FROM products WHERE id = ? AND status = 1");
    $stmt->execute([$product_id]);
    $product = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($product && $product['stock'] >= $qty) {
        if (!isset($_SESSION['cart'])) $_SESSION['cart'] = [];

        if (isset($_SESSION['cart'][$product_id])) {
            $_SESSION['cart'][$product_id]['qty'] += $qty;
        } else {
            $_SESSION['cart'][$product_id] = [
                'name'  => $product['name'],
                'price' => $product['price'],
                'qty'   => $qty,
                'image' => $product['image']
            ];
        }
        setFlash('success', 'Product added to cart!');
    } else {
        setFlash('danger', 'Not enough stock');
    }
    redirect($_POST['redirect'] ?? 'home');
}

// ----- Update Cart -----
if ($action === 'update_cart') {
    if (!verifyCsrf($_POST['csrf_token'] ?? '')) {
        setFlash('danger', 'Invalid request');
        redirect('cart');
    }

    foreach ($_POST['qty'] as $id => $qty) {
        $qty = (int)$qty;
        if ($qty <= 0) {
            unset($_SESSION['cart'][$id]);
        } else {
            $_SESSION['cart'][$id]['qty'] = $qty;
        }
    }
    setFlash('success', 'Cart updated');
    redirect('cart');
}

// ----- Place Order -----
if ($action === 'place_order') {
    if (!verifyCsrf($_POST['csrf_token'] ?? '')) {
        setFlash('danger', 'Invalid request');
        redirect('checkout');
    }

    if (!isLoggedIn()) {
        setFlash('warning', 'Please login to place order');
        redirect('login');
    }
    if (empty($_SESSION['cart'])) {
        setFlash('danger', 'Cart is empty');
        redirect('cart');
    }

    $total = 0;
    foreach ($_SESSION['cart'] as $item) {
        $total += $item['price'] * $item['qty'];
    }

    $order_number = 'ORD-' . strtoupper(uniqid());
    $address = trim($_POST['address']);
    $phone   = trim($_POST['phone']);
    $notes   = trim($_POST['notes']);

    try {
        $pdo->beginTransaction();

        $stmt = $pdo->prepare("INSERT INTO orders (user_id, order_number, total_amount, shipping_address, phone, notes) VALUES (?, ?, ?, ?, ?, ?)");
        $stmt->execute([$_SESSION['user_id'], $order_number, $total, $address, $phone, $notes]);
        $order_id = $pdo->lastInsertId();

        $stmtItem = $pdo->prepare("INSERT INTO order_items (order_id, product_id, quantity, price) VALUES (?, ?, ?, ?)");
        $stmtStock = $pdo->prepare("UPDATE products SET stock = stock - ? WHERE id = ?");

        foreach ($_SESSION['cart'] as $pid => $item) {
            $stmtItem->execute([$order_id, $pid, $item['qty'], $item['price']]);
            $stmtStock->execute([$item['qty'], $pid]);
        }

        $pdo->commit();
        unset($_SESSION['cart']);
        setFlash('success', "Order placed successfully! Order No: $order_number");
        redirect('my_orders');
    } catch (Exception $e) {
        $pdo->rollBack();
        setFlash('danger', 'Order failed: ' . $e->getMessage());
        redirect('checkout');
    }
}

// ----- Admin: Add/Edit Category -----
if ($action === 'save_category' && isAdmin()) {
    if (!verifyCsrf($_POST['csrf_token'] ?? '')) {
        setFlash('danger', 'Invalid request');
        redirect('admin_categories');
    }

    $id   = $_POST['id'] ?? null;
    $name = trim($_POST['name']);
    $desc = trim($_POST['description']);

    if ($id) {
        $stmt = $pdo->prepare("UPDATE categories SET name=?, description=? WHERE id=?");
        $stmt->execute([$name, $desc, $id]);
        setFlash('success', 'Category updated');
    } else {
        $stmt = $pdo->prepare("INSERT INTO categories (name, description) VALUES (?, ?)");
        $stmt->execute([$name, $desc]);
        setFlash('success', 'Category added');
    }
    redirect('admin_categories');
}

// ----- Admin: Add/Edit Product -----
if ($action === 'save_product' && isAdmin()) {
    if (!verifyCsrf($_POST['csrf_token'] ?? '')) {
        setFlash('danger', 'Invalid request');
        redirect('admin_products');
    }

    $id          = $_POST['id'] ?? null;
    $category_id = $_POST['category_id'];
    $name        = trim($_POST['name']);
    $desc        = trim($_POST['description']);
    $price       = $_POST['price'];
    $stock       = $_POST['stock'];
    $min_stock   = $_POST['min_stock'];
    $status      = $_POST['status'];

    $image = $_POST['old_image'] ?? '';
    if (!empty($_FILES['image']['name'])) {
        $ext = pathinfo($_FILES['image']['name'], PATHINFO_EXTENSION);
        $image = time() . '_' . uniqid() . '.' . $ext;
        if (!is_dir('uploads')) mkdir('uploads', 0755, true);
        move_uploaded_file($_FILES['image']['tmp_name'], 'uploads/' . $image);
    }

    if ($id) {
        $stmt = $pdo->prepare("UPDATE products SET category_id=?, name=?, description=?, price=?, stock=?, min_stock=?, status=?, image=? WHERE id=?");
        $stmt->execute([$category_id, $name, $desc, $price, $stock, $min_stock, $status, $image, $id]);
        setFlash('success', 'Product updated');
    } else {
        $stmt = $pdo->prepare("INSERT INTO products (category_id, name, description, price, stock, min_stock, status, image) VALUES (?,?,?,?,?,?,?,?)");
        $stmt->execute([$category_id, $name, $desc, $price, $stock, $min_stock, $status, $image]);
        setFlash('success', 'Product added');
    }
    redirect('admin_products');
}

// ----- Admin: Update Order Status -----
if ($action === 'update_order_status' && isAdmin()) {
    if (!verifyCsrf($_POST['csrf_token'] ?? '')) {
        setFlash('danger', 'Invalid request');
        redirect('admin_orders');
    }

    $stmt = $pdo->prepare("UPDATE orders SET status = ? WHERE id = ?");
    $stmt->execute([$_POST['status'], $_POST['order_id']]);
    setFlash('success', 'Order status updated');
    redirect('admin_orders');
}

// ----- Admin: Delete Product -----
if ($action === 'delete_product' && isAdmin()) {
    if (!verifyCsrf($_POST['csrf_token'] ?? '')) {
        setFlash('danger', 'Invalid request');
        redirect('admin_products');
    }

    $stmt = $pdo->prepare("DELETE FROM products WHERE id = ?");
    $stmt->execute([$_POST['id']]);
    setFlash('success', 'Product deleted');
    redirect('admin_products');
}

// ================== HTML START ==================
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Sweet Bakery System</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css" rel="stylesheet">
    <style>
        body { background: #c26e29ec; }
        .navbar { background: #5c3b01f0 !important; }
        .btn-bakery { background: #5b4838; color: white; border: none; }
        .btn-bakery:hover { background: #a3632e; color: white; }
        .card-product { transition: 0.3s; border: none; box-shadow: 0 4px 12px rgba(8, 230, 78, 0.9); }
        .card-product:hover { transform: translateY(-5px); }
        .product-img { height: 200px; object-fit: cover; }
        .admin-sidebar { min-height: 100vh; background: #3e2723; }
        .admin-sidebar a { color: #f99109; text-decoration: none; display: block; padding: 12px 20px; }
        .admin-sidebar a:hover, .admin-sidebar a.active { background: #5c3a21; color: white; }
        .product-detail-img { max-height: 400px; object-fit: cover; border-radius: 8px; }
    </style>
</head>
<body>

<!-- ================== NAVBAR ================== -->
<nav class="navbar navbar-expand-lg navbar-dark sticky-top">
    <div class="container">
        <a class="navbar-brand fw-bold" href="?page=home">
            <i class="fas fa-bread-slice me-2"></i>Sweet Bakery
        </a>
        <button class="navbar-toggler" type="button" data-bs-toggle="collapse" data-bs-target="#nav">
            <span class="navbar-toggler-icon"></span>
        </button>
        <div class="collapse navbar-collapse" id="nav">
            <ul class="navbar-nav me-auto">
                <li class="nav-item"><a class="nav-link" href="?page=home">Home</a></li>
                <li class="nav-item"><a class="nav-link" href="?page=cart">
                    Cart 
                    <?php if (!empty($_SESSION['cart'])): ?>
                        <span class="badge bg-warning text-dark"><?= count($_SESSION['cart']) ?></span>
                    <?php endif; ?>
                </a></li>
                <?php if (isLoggedIn()): ?>
                    <li class="nav-item"><a class="nav-link" href="?page=my_orders">My Orders</a></li>
                <?php endif; ?>
            </ul>
            <ul class="navbar-nav">
                <?php if (isLoggedIn()): ?>
                    <li class="nav-item">
                        <span class="nav-link text-warning">Hi, <?= htmlspecialchars($_SESSION['name']) ?></span>
                    </li>
                    <?php if (isAdmin()): ?>
                        <li class="nav-item"><a class="nav-link" href="?page=admin_dashboard">Admin Panel</a></li>
                    <?php endif; ?>
                    <li class="nav-item"><a class="nav-link" href="?page=logout">Logout</a></li>
                <?php else: ?>
                    <li class="nav-item"><a class="nav-link" href="?page=login">Login</a></li>
                    <li class="nav-item"><a class="nav-link" href="?page=register">Register</a></li>
                <?php endif; ?>
            </ul>
        </div>
    </div>
</nav>

<div class="container my-4">
    <?php showFlash(); ?>

    <?php
    // ================== PAGE ROUTING ==================
    switch ($page) {

        // ================== HOME (with Search + Filter) ==================
        case 'home':
            $search = trim($_GET['search'] ?? '');
            $category_id = (int)($_GET['category'] ?? 0);

            $sql = "SELECT p.*, c.name as category_name 
                    FROM products p 
                    LEFT JOIN categories c ON p.category_id = c.id 
                    WHERE p.status = 1";
            $params = [];

            if ($search !== '') {
                $sql .= " AND (p.name LIKE ? OR p.description LIKE ?)";
                $params[] = "%$search%";
                $params[] = "%$search%";
            }
            if ($category_id > 0) {
                $sql .= " AND p.category_id = ?";
                $params[] = $category_id;
            }

            $sql .= " ORDER BY p.id DESC";
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
            $products = $stmt->fetchAll();

            $categories = $pdo->query("SELECT * FROM categories ORDER BY name")->fetchAll();
            ?>
            <div class="text-center mb-4">
                <h1 class="display-5 fw-bold" style="color:#5c3a21;">Freshly Baked Everyday</h1>
                <p class="lead text-muted">Delicious cakes, breads & pastries made with love</p>
            </div>

            <!-- Search & Filter -->
            <form method="GET" class="row g-3 mb-4">
                <input type="hidden" name="page" value="home">
                <div class="col-md-5">
                    <input type="text" name="search" class="form-control" placeholder="Search products..." value="<?= htmlspecialchars($search) ?>">
                </div>
                <div class="col-md-4">
                    <select name="category" class="form-select">
                        <option value="0">All Categories</option>
                        <?php foreach ($categories as $c): ?>
                            <option value="<?= $c['id'] ?>" <?= $category_id == $c['id'] ? 'selected' : '' ?>>
                                <?= htmlspecialchars($c['name']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-3">
                    <button class="btn btn-bakery w-100"><i class="fas fa-search"></i> Search</button>
                </div>
            </form>

            <div class="row g-4">
                <?php if (empty($products)): ?>
                    <div class="col-12"><div class="alert alert-info">No products found.</div></div>
                <?php endif; ?>

                <?php foreach ($products as $p): ?>
                    <div class="col-md-3 col-sm-6">
                        <div class="card card-product h-100">
                            <a href="?page=product&id=<?= $p['id'] ?>">
                                <img src="uploads/<?= $p['image'] ?: 'https://via.placeholder.com/300x200?text=No+Image' ?>" 
                                     class="card-img-top product-img" alt="<?= htmlspecialchars($p['name']) ?>">
                            </a>
                            <div class="card-body">
                                <small class="text-muted"><?= htmlspecialchars($p['category_name'] ?? 'Uncategorized') ?></small>
                                <h5 class="card-title">
                                    <a href="?page=product&id=<?= $p['id'] ?>" class="text-decoration-none text-dark">
                                        <?= htmlspecialchars($p['name']) ?>
                                    </a>
                                </h5>
                                <p class="fw-bold text-danger fs-5">$<?= number_format($p['price'], 2) ?></p>
                                <p class="small text-muted">Stock: <?= $p['stock'] ?></p>
                                <form method="POST">
                                    <input type="hidden" name="action" value="add_to_cart">
                                    <input type="hidden" name="csrf_token" value="<?= generateCsrf() ?>">
                                    <input type="hidden" name="product_id" value="<?= $p['id'] ?>">
                                    <input type="hidden" name="quantity" value="1">
                                    <input type="hidden" name="redirect" value="home">
                                    <button class="btn btn-bakery w-100" <?= $p['stock'] < 1 ? 'disabled' : '' ?>>
                                        <i class="fas fa-cart-plus"></i> Add to Cart
                                    </button>
                                </form>
                            </div>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
            <?php
            break;

        // ================== PRODUCT DETAIL ==================
        case 'product':
            $id = (int)($_GET['id'] ?? 0);
            $stmt = $pdo->prepare("SELECT p.*, c.name as category_name FROM products p LEFT JOIN categories c ON p.category_id = c.id WHERE p.id = ? AND p.status = 1");
            $stmt->execute([$id]);
            $product = $stmt->fetch();

            if (!$product) {
                setFlash('danger', 'Product not found');
                redirect('home');
            }
            ?>
            <div class="row">
                <div class="col-md-6">
                    <img src="uploads/<?= $product['image'] ?: 'https://via.placeholder.com/500x400?text=No+Image' ?>" 
                         class="img-fluid product-detail-img w-100" alt="<?= htmlspecialchars($product['name']) ?>">
                </div>
                <div class="col-md-6">
                    <nav aria-label="breadcrumb">
                        <ol class="breadcrumb">
                            <li class="breadcrumb-item"><a href="?page=home">Home</a></li>
                            <li class="breadcrumb-item active"><?= htmlspecialchars($product['name']) ?></li>
                        </ol>
                    </nav>

                    <h2 class="fw-bold" style="color:#5c3a21;"><?= htmlspecialchars($product['name']) ?></h2>
                    <p class="text-muted"><?= htmlspecialchars($product['category_name'] ?? 'Uncategorized') ?></p>
                    <h3 class="text-danger mb-3">$<?= number_format($product['price'], 2) ?></h3>
                    
                    <p><?= nl2br(htmlspecialchars($product['description'] ?: 'No description available.')) ?></p>
                    
                    <p class="mb-3">
                        <strong>Stock:</strong> 
                        <?php if ($product['stock'] > 0): ?>
                            <span class="text-success"><?= $product['stock'] ?> available</span>
                        <?php else: ?>
                            <span class="text-danger">Out of stock</span>
                        <?php endif; ?>
                    </p>

                    <?php if ($product['stock'] > 0): ?>
                        <form method="POST" class="row g-2 align-items-end">
                            <input type="hidden" name="action" value="add_to_cart">
                            <input type="hidden" name="csrf_token" value="<?= generateCsrf() ?>">
                            <input type="hidden" name="product_id" value="<?= $product['id'] ?>">
                            <input type="hidden" name="redirect" value="product&id=<?= $product['id'] ?>">
                            
                            <div class="col-auto">
                                <label class="form-label">Quantity</label>
                                <input type="number" name="quantity" class="form-control" value="1" min="1" max="<?= $product['stock'] ?>" style="width:100px;">
                            </div>
                            <div class="col-auto">
                                <button class="btn btn-bakery btn-lg">
                                    <i class="fas fa-cart-plus"></i> Add to Cart
                                </button>
                            </div>
                        </form>
                    <?php endif; ?>
                </div>
            </div>
            <?php
            break;

        // ================== CART ==================
        case 'cart':
            ?>
            <h2 class="mb-4">Shopping Cart</h2>
            <?php if (empty($_SESSION['cart'])): ?>
                <div class="alert alert-info">Your cart is empty. <a href="?page=home">Continue shopping</a></div>
            <?php else: ?>
                <form method="POST">
                    <input type="hidden" name="action" value="update_cart">
                    <input type="hidden" name="csrf_token" value="<?= generateCsrf() ?>">
                    <div class="table-responsive">
                        <table class="table table-bordered bg-white">
                            <thead class="table-dark">
                                <tr>
                                    <th>Product</th>
                                    <th>Price</th>
                                    <th width="120">Qty</th>
                                    <th>Subtotal</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php $total = 0; foreach ($_SESSION['cart'] as $id => $item): 
                                    $sub = $item['price'] * $item['qty'];
                                    $total += $sub;
                                ?>
                                <tr>
                                    <td><?= htmlspecialchars($item['name']) ?></td>
                                    <td>$<?= number_format($item['price'], 2) ?></td>
                                    <td>
                                        <input type="number" name="qty[<?= $id ?>]" value="<?= $item['qty'] ?>" min="0" class="form-control">
                                    </td>
                                    <td>$<?= number_format($sub, 2) ?></td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                            <tfoot>
                                <tr>
                                    <th colspan="3" class="text-end">Total:</th>
                                    <th>$<?= number_format($total, 2) ?></th>
                                </tr>
                            </tfoot>
                        </table>
                    </div>
                    <div class="d-flex justify-content-between">
                        <button type="submit" class="btn btn-secondary">Update Cart</button>
                        <a href="?page=checkout" class="btn btn-bakery btn-lg">Proceed to Checkout</a>
                    </div>
                </form>
            <?php endif;
            break;

        // ================== CHECKOUT ==================
        case 'checkout':
            if (empty($_SESSION['cart'])) {
                setFlash('warning', 'Cart is empty');
                redirect('cart');
            }
            if (!isLoggedIn()) {
                setFlash('warning', 'Please login first');
                redirect('login');
            }
            $total = 0;
            foreach ($_SESSION['cart'] as $item) $total += $item['price'] * $item['qty'];
            ?>
            <h2 class="mb-4">Checkout</h2>
            <div class="row">
                <div class="col-md-7">
                    <div class="card">
                        <div class="card-body">
                            <form method="POST">
                                <input type="hidden" name="action" value="place_order">
                                <input type="hidden" name="csrf_token" value="<?= generateCsrf() ?>">
                                <div class="mb-3">
                                    <label class="form-label">Shipping Address</label>
                                    <textarea name="address" class="form-control" required rows="3"></textarea>
                                </div>
                                <div class="mb-3">
                                    <label class="form-label">Phone</label>
                                    <input type="text" name="phone" class="form-control" required>
                                </div>
                                <div class="mb-3">
                                    <label class="form-label">Order Notes (optional)</label>
                                    <textarea name="notes" class="form-control" rows="2"></textarea>
                                </div>
                                <button type="submit" class="btn btn-bakery btn-lg w-100">Place Order - $<?= number_format($total, 2) ?></button>
                            </form>
                        </div>
                    </div>
                </div>
                <div class="col-md-5">
                    <div class="card">
                        <div class="card-header bg-dark text-white">Order Summary</div>
                        <ul class="list-group list-group-flush">
                            <?php foreach ($_SESSION['cart'] as $item): ?>
                                <li class="list-group-item d-flex justify-content-between">
                                    <span><?= htmlspecialchars($item['name']) ?> × <?= $item['qty'] ?></span>
                                    <span>$<?= number_format($item['price'] * $item['qty'], 2) ?></span>
                                </li>
                            <?php endforeach; ?>
                            <li class="list-group-item d-flex justify-content-between fw-bold">
                                <span>Total</span>
                                <span>$<?= number_format($total, 2) ?></span>
                            </li>
                        </ul>
                    </div>
                </div>
            </div>
            <?php
            break;

        // ================== LOGIN ==================
        case 'login':
            ?>
            <div class="row justify-content-center">
                <div class="col-md-5">
                    <div class="card shadow">
                        <div class="card-body p-4">
                            <h3 class="text-center mb-4">Login</h3>
                            <form method="POST">
                                <input type="hidden" name="action" value="login">
                                <input type="hidden" name="csrf_token" value="<?= generateCsrf() ?>">
                                <div class="mb-3">
                                    <label class="form-label">Email</label>
                                    <input type="email" name="email" class="form-control" required>
                                </div>
                                <div class="mb-3">
                                    <label class="form-label">Password</label>
                                    <input type="password" name="password" class="form-control" required>
                                </div>
                                <button class="btn btn-bakery w-100">Login</button>
                            </form>
                            <p class="text-center mt-3">Don't have account? <a href="?page=register">Register</a></p>
                            <hr>
                            <p class="small text-muted text-center">Admin: admin@bakery.com / password</p>
                        </div>
                    </div>
                </div>
            </div>
            <?php
            break;

        // ================== REGISTER ==================
        case 'register':
            ?>
            <div class="row justify-content-center">
                <div class="col-md-5">
                    <div class="card shadow">
                        <div class="card-body p-4">
                            <h3 class="text-center mb-4">Register</h3>
                            <form method="POST">
                                <input type="hidden" name="action" value="register">
                                <input type="hidden" name="csrf_token" value="<?= generateCsrf() ?>">
                                <div class="mb-3">
                                    <label class="form-label">Full Name</label>
                                    <input type="text" name="name" class="form-control" required>
                                </div>
                                <div class="mb-3">
                                    <label class="form-label">Email</label>
                                    <input type="email" name="email" class="form-control" required>
                                </div>
                                <div class="mb-3">
                                    <label class="form-label">Phone</label>
                                    <input type="text" name="phone" class="form-control">
                                </div>
                                <div class="mb-3">
                                    <label class="form-label">Password</label>
                                    <input type="password" name="password" class="form-control" required>
                                </div>
                                <button class="btn btn-bakery w-100">Create Account</button>
                            </form>
                            <p class="text-center mt-3">Already have account? <a href="?page=login">Login</a></p>
                        </div>
                    </div>
                </div>
            </div>
            <?php
            break;

        // ================== MY ORDERS ==================
        case 'my_orders':
            if (!isLoggedIn()) redirect('login');
            $stmt = $pdo->prepare("SELECT * FROM orders WHERE user_id = ? ORDER BY created_at DESC");
            $stmt->execute([$_SESSION['user_id']]);
            $orders = $stmt->fetchAll();
            ?>
            <h2 class="mb-4">My Orders</h2>
            <?php if (!$orders): ?>
                <div class="alert alert-info">You have no orders yet.</div>
            <?php else: ?>
                <div class="table-responsive">
                    <table class="table table-bordered bg-white">
                        <thead class="table-dark">
                            <tr>
                                <th>Order No</th>
                                <th>Date</th>
                                <th>Total</th>
                                <th>Status</th>
                                <th>Action</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($orders as $o): ?>
                            <tr>
                                <td><?= $o['order_number'] ?></td>
                                <td><?= date('d M Y H:i', strtotime($o['created_at'])) ?></td>
                                <td>$<?= number_format($o['total_amount'], 2) ?></td>
                                <td>
                                    <span class="badge bg-<?= $o['status']=='Delivered'?'success':($o['status']=='Cancelled'?'danger':'warning') ?>">
                                        <?= $o['status'] ?>
                                    </span>
                                </td>
                                <td>
                                    <a href="?page=order_detail&id=<?= $o['id'] ?>" class="btn btn-sm btn-outline-primary">View Details</a>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif;
            break; 

        // ================== CUSTOMER ORDER DETAIL ==================
        case 'order_detail':
            if (!isLoggedIn()) redirect('login');
            $id = (int)($_GET['id'] ?? 0);

            $stmt = $pdo->prepare("SELECT * FROM orders WHERE id = ? AND user_id = ?");
            $stmt->execute([$id, $_SESSION['user_id']]);
            $order = $stmt->fetch();

            if (!$order) {
                setFlash('danger', 'Order not found');
                redirect('my_orders');
            }

            $stmt = $pdo->prepare("SELECT oi.*, p.name as product_name 
                                   FROM order_items oi 
                                   LEFT JOIN products p ON oi.product_id = p.id 
                                   WHERE oi.order_id = ?");
            $stmt->execute([$id]);
            $items = $stmt->fetchAll();
            ?>
            <div class="d-flex justify-content-between align-items-center mb-4">
                <h2>Order Details</h2>
                <a href="?page=my_orders" class="btn btn-secondary">← Back to Orders</a>
            </div>

            <div class="row">
                <div class="col-md-8">
                    <div class="card mb-4">
                        <div class="card-header bg-dark text-white">Order Items</div>
                        <div class="table-responsive">
                            <table class="table mb-0">
                                <thead>
                                    <tr>
                                        <th>Product</th>
                                        <th>Price</th>
                                        <th>Qty</th>
                                        <th>Subtotal</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($items as $item): ?>
                                    <tr>
                                        <td><?= htmlspecialchars($item['product_name'] ?? 'Deleted Product') ?></td>
                                        <td>$<?= number_format($item['price'], 2) ?></td>
                                        <td><?= $item['quantity'] ?></td>
                                        <td>$<?= number_format($item['price'] * $item['quantity'], 2) ?></td>
                                    </tr>
                                    <?php endforeach; ?>
                                </tbody>
                                <tfoot>
                                    <tr>
                                        <th colspan="3" class="text-end">Total</th>
                                        <th>$<?= number_format($order['total_amount'], 2) ?></th>
                                    </tr>
                                </tfoot>
                            </table>
                        </div>
                    </div>
                </div>
                <div class="col-md-4">
                    <div class="card">
                        <div class="card-header bg-dark text-white">Order Information</div>
                        <div class="card-body">
                            <p><strong>Order No:</strong><br><?= $order['order_number'] ?></p>
                            <p><strong>Date:</strong><br><?= date('d M Y H:i', strtotime($order['created_at'])) ?></p>
                            <p><strong>Status:</strong><br>
                                <span class="badge bg-<?= $order['status']=='Delivered'?'success':($order['status']=='Cancelled'?'danger':'warning') ?>">
                                    <?= $order['status'] ?>
                                </span>
                            </p>
                            <p><strong>Phone:</strong><br><?= htmlspecialchars($order['phone']) ?></p>
                            <p><strong>Shipping Address:</strong><br><?= nl2br(htmlspecialchars($order['shipping_address'])) ?></p>
                            <?php if ($order['notes']): ?>
                                <p><strong>Notes:</strong><br><?= nl2br(htmlspecialchars($order['notes'])) ?></p>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            </div>
            <?php
            break;

        // ================== ADMIN DASHBOARD ==================
        case 'admin_dashboard':
            if (!isAdmin()) redirect('home');
            $totalProducts = $pdo->query("SELECT COUNT(*) FROM products")->fetchColumn();
            $totalOrders   = $pdo->query("SELECT COUNT(*) FROM orders")->fetchColumn();
            $pendingOrders = $pdo->query("SELECT COUNT(*) FROM orders WHERE status='Pending'")->fetchColumn();
            $lowStock      = $pdo->query("SELECT COUNT(*) FROM products WHERE stock <= min_stock")->fetchColumn();
            ?>
            <div class="row">
                <div class="col-md-3">
                    <div class="admin-sidebar p-0">
                        <div class="p-3 text-white fw-bold border-bottom">Admin Panel</div>
                        <a href="?page=admin_dashboard" class="active">Dashboard</a>
                        <a href="?page=admin_categories">Categories</a>
                        <a href="?page=admin_products">Products</a>
                        <a href="?page=admin_orders">Orders</a>
                        <a href="?page=admin_inventory">Inventory</a>
                        <a href="?page=home">← Back to Shop</a>
                    </div>
                </div>
                <div class="col-md-9">
                    <h2 class="mb-4">Dashboard</h2>
                    <div class="row g-3">
                        <div class="col-md-3">
                            <div class="card text-white bg-primary">
                                <div class="card-body">
                                    <h5>Products</h5>
                                    <h2><?= $totalProducts ?></h2>
                                </div>
                            </div>
                        </div>
                        <div class="col-md-3">
                            <div class="card text-white bg-success">
                                <div class="card-body">
                                    <h5>Total Orders</h5>
                                    <h2><?= $totalOrders ?></h2>
                                </div>
                            </div>
                        </div>
                        <div class="col-md-3">
                            <div class="card text-white bg-warning">
                                <div class="card-body">
                                    <h5>Pending</h5>
                                    <h2><?= $pendingOrders ?></h2>
                                </div>
                            </div>
                        </div>
                        <div class="col-md-3">
                            <div class="card text-white bg-danger">
                                <div class="card-body">
                                    <h5>Low Stock</h5>
                                    <h2><?= $lowStock ?></h2>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
            <?php
            break;

        // ================== ADMIN CATEGORIES ==================
        case 'admin_categories':
            if (!isAdmin()) redirect('home');
            $categories = $pdo->query("SELECT * FROM categories ORDER BY name")->fetchAll();
            $edit = null;
            if (isset($_GET['edit'])) {
                $stmt = $pdo->prepare("SELECT * FROM categories WHERE id = ?");
                $stmt->execute([$_GET['edit']]);
                $edit = $stmt->fetch();
            }
            ?>
            <div class="row">
                <div class="col-md-3">
                    <div class="admin-sidebar p-0">
                        <div class="p-3 text-white fw-bold border-bottom">Admin Panel</div>
                        <a href="?page=admin_dashboard">Dashboard</a>
                        <a href="?page=admin_categories" class="active">Categories</a>
                        <a href="?page=admin_products">Products</a>
                        <a href="?page=admin_orders">Orders</a>
                        <a href="?page=admin_inventory">Inventory</a>
                        <a href="?page=home">← Back to Shop</a>
                    </div>
                </div>
                <div class="col-md-9">
                    <h2 class="mb-4">Manage Categories</h2>
                    <div class="row">
                        <div class="col-md-5">
                            <div class="card">
                                <div class="card-header"><?= $edit ? 'Edit' : 'Add' ?> Category</div>
                                <div class="card-body">
                                    <form method="POST">
                                        <input type="hidden" name="action" value="save_category">
                                        <input type="hidden" name="csrf_token" value="<?= generateCsrf() ?>">
                                        <?php if ($edit): ?>
                                            <input type="hidden" name="id" value="<?= $edit['id'] ?>">
                                        <?php endif; ?>
                                        <div class="mb-3">
                                            <label class="form-label">Name</label>
                                            <input type="text" name="name" class="form-control" value="<?= $edit['name'] ?? '' ?>" required>
                                        </div>
                                        <div class="mb-3">
                                            <label class="form-label">Description</label>
                                            <textarea name="description" class="form-control" rows="3"><?= $edit['description'] ?? '' ?></textarea>
                                        </div>
                                        <button class="btn btn-bakery"><?= $edit ? 'Update' : 'Add' ?> Category</button>
                                        <?php if ($edit): ?>
                                            <a href="?page=admin_categories" class="btn btn-secondary">Cancel</a>
                                        <?php endif; ?>
                                    </form>
                                </div>
                            </div>
                        </div>
                        <div class="col-md-7">
                            <table class="table table-bordered bg-white">
                                <thead>
                                    <tr>
                                        <th>Name</th>
                                        <th>Action</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($categories as $c): ?>
                                    <tr>
                                        <td><?= htmlspecialchars($c['name']) ?></td>
                                        <td>
                                            <a href="?page=admin_categories&edit=<?= $c['id'] ?>" class="btn btn-sm btn-primary">Edit</a>
                                        </td>
                                    </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>
            <?php
            break;

        // ================== ADMIN PRODUCTS ==================
        case 'admin_products':
            if (!isAdmin()) redirect('home');
            $products = $pdo->query("SELECT p.*, c.name as cat_name FROM products p LEFT JOIN categories c ON p.category_id = c.id ORDER BY p.id DESC")->fetchAll();
            $categories = $pdo->query("SELECT * FROM categories")->fetchAll();
            $edit = null;
            if (isset($_GET['edit'])) {
                $stmt = $pdo->prepare("SELECT * FROM products WHERE id = ?");
                $stmt->execute([$_GET['edit']]);
                $edit = $stmt->fetch();
            }
            ?>
            <div class="row">
                <div class="col-md-3">
                    <div class="admin-sidebar p-0">
                        <div class="p-3 text-white fw-bold border-bottom">Admin Panel</div>
                        <a href="?page=admin_dashboard">Dashboard</a>
                        <a href="?page=admin_categories">Categories</a>
                        <a href="?page=admin_products" class="active">Products</a>
                        <a href="?page=admin_orders">Orders</a>
                        <a href="?page=admin_inventory">Inventory</a>
                        <a href="?page=home">← Back to Shop</a>
                    </div>
                </div>
                <div class="col-md-9">
                    <h2 class="mb-4">Manage Products</h2>

                    <div class="card mb-4">
                        <div class="card-header"><?= $edit ? 'Edit' : 'Add New' ?> Product</div>
                        <div class="card-body">
                            <form method="POST" enctype="multipart/form-data">
                                <input type="hidden" name="action" value="save_product">
                                <input type="hidden" name="csrf_token" value="<?= generateCsrf() ?>">
                                <?php if ($edit): ?>
                                    <input type="hidden" name="id" value="<?= $edit['id'] ?>">
                                    <input type="hidden" name="old_image" value="<?= $edit['image'] ?>">
                                <?php endif; ?>
                                <div class="row g-3">
                                    <div class="col-md-6">
                                        <label class="form-label">Product Name</label>
                                        <input type="text" name="name" class="form-control" value="<?= $edit['name'] ?? '' ?>" required>
                                    </div>
                                    <div class="col-md-6">
                                        <label class="form-label">Category</label>
                                        <select name="category_id" class="form-select" required>
                                            <option value="">Select Category</option>
                                            <?php foreach ($categories as $c): ?>
                                                <option value="<?= $c['id'] ?>" <?= ($edit['category_id'] ?? '') == $c['id'] ? 'selected' : '' ?>>
                                                    <?= htmlspecialchars($c['name']) ?>
                                                </option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>
                                    <div class="col-md-4">
                                        <label class="form-label">Price</label>
                                        <input type="number" step="0.01" name="price" class="form-control" value="<?= $edit['price'] ?? '' ?>" required>
                                    </div>
                                    <div class="col-md-4">
                                        <label class="form-label">Stock</label>
                                        <input type="number" name="stock" class="form-control" value="<?= $edit['stock'] ?? 0 ?>" required>
                                    </div>
                                    <div class="col-md-4">
                                        <label class="form-label">Min Stock Alert</label>
                                        <input type="number" name="min_stock" class="form-control" value="<?= $edit['min_stock'] ?? 5 ?>">
                                    </div>
                                    <div class="col-md-6">
                                        <label class="form-label">Status</label>
                                        <select name="status" class="form-select">
                                            <option value="1" <?= ($edit['status'] ?? 1) == 1 ? 'selected' : '' ?>>Active</option>
                                            <option value="0" <?= ($edit['status'] ?? 1) == 0 ? 'selected' : '' ?>>Inactive</option>
                                        </select>
                                    </div>
                                    <div class="col-md-6">
                                        <label class="form-label">Product Image</label>
                                        <input type="file" name="image" class="form-control" accept="image/*">
                                        <?php if (!empty($edit['image'])): ?>
                                            <small class="text-muted">Current: <?= $edit['image'] ?></small>
                                        <?php endif; ?>
                                    </div>
                                    <div class="col-12">
                                        <label class="form-label">Description</label>
                                        <textarea name="description" class="form-control" rows="3"><?= $edit['description'] ?? '' ?></textarea>
                                    </div>
                                    <div class="col-12">
                                        <button class="btn btn-bakery"><?= $edit ? 'Update Product' : 'Add Product' ?></button>
                                        <?php if ($edit): ?>
                                            <a href="?page=admin_products" class="btn btn-secondary">Cancel</a>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            </form>
                        </div>
                    </div>

                    <div class="table-responsive">
                        <table class="table table-bordered bg-white table-sm">
                            <thead class="table-dark">
                                <tr>
                                    <th>Image</th>
                                    <th>Name</th>
                                    <th>Category</th>
                                    <th>Price</th>
                                    <th>Stock</th>
                                    <th>Status</th>
                                    <th>Action</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($products as $p): ?>
                                <tr>
                                    <td>
                                        <?php if ($p['image']): ?>
                                            <img src="uploads/<?= $p['image'] ?>" width="50" height="50" style="object-fit:cover">
                                        <?php else: ?>
                                            No Image
                                        <?php endif; ?>
                                    </td>
                                    <td><?= htmlspecialchars($p['name']) ?></td>
                                    <td><?= htmlspecialchars($p['cat_name'] ?? '-') ?></td>
                                    <td>$<?= number_format($p['price'], 2) ?></td>
                                    <td>
                                        <span class="<?= $p['stock'] <= $p['min_stock'] ? 'text-danger fw-bold' : '' ?>">
                                            <?= $p['stock'] ?>
                                        </span>
                                    </td>
                                    <td><?= $p['status'] ? 'Active' : 'Inactive' ?></td>
                                    <td>
                                        <a href="?page=admin_products&edit=<?= $p['id'] ?>" class="btn btn-sm btn-primary">Edit</a>
                                        <form method="POST" style="display:inline" onsubmit="return confirm('Delete this product?')">
                                            <input type="hidden" name="action" value="delete_product">
                                            <input type="hidden" name="csrf_token" value="<?= generateCsrf() ?>">
                                            <input type="hidden" name="id" value="<?= $p['id'] ?>">
                                            <button class="btn btn-sm btn-danger">Delete</button>
                                        </form>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
            <?php
            break;

        // ================== ADMIN ORDERS ==================
        case 'admin_orders':
            if (!isAdmin()) redirect('home');
            $orders = $pdo->query("SELECT o.*, u.name as customer FROM orders o LEFT JOIN users u ON o.user_id = u.id ORDER BY o.created_at DESC")->fetchAll();
            ?>
            <div class="row">
                <div class="col-md-3">
                    <div class="admin-sidebar p-0">
                         <div class="p-3 text-white fw-bold border-bottom">Admin Panel</div>
                        <a href="?page=admin_dashboard">Dashboard</a>
                        <a href="?page=admin_categories">Categories</a>
                        <a href="?page=admin_products">Products</a>
                        <a href="?page=admin_orders" class="active">Orders</a>
                        <a href="?page=admin_inventory">Inventory</a>
                        <a href="?page=home">← Back to Shop</a>
                    </div>
                </div>
                <div class="col-md-9">
                    <h2 class="mb-4">Manage Orders</h2>
                    <div class="table-responsive">
                        <table class="table table-bordered bg-white">
                            <thead class="table-dark">
                                <tr>
                                    <th>Order No</th>
                                    <th>Customer</th>
                                    <th>Total</th>
                                    <th>Status</th>
                                    <th>Date</th>
                                    <th>Action</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($orders as $o): ?>
                                <tr>
                                    <td><?= $o['order_number'] ?></td>
                                    <td><?= htmlspecialchars($o['customer'] ?? 'Guest') ?></td>
                                    <td>$<?= number_format($o['total_amount'], 2) ?></td>
                                    <td>
                                        <form method="POST" class="d-flex gap-1">
                                            <input type="hidden" name="action" value="update_order_status">
                                            <input type="hidden" name="csrf_token" value="<?= generateCsrf() ?>">
                                            <input type="hidden" name="order_id" value="<?= $o['id'] ?>">
                                            <select name="status" class="form-select form-select-sm">
                                                <?php foreach (['Pending','Processing','Delivered','Cancelled'] as $s): ?>
                                                    <option value="<?= $s ?>" <?= $o['status']==$s?'selected':'' ?>><?= $s ?></option>
                                                <?php endforeach; ?>
                                            </select>
                                            <button class="btn btn-sm btn-primary">Save</button>
                                        </form>
                                    </td>
                                    <td><?= date('d M Y', strtotime($o['created_at'])) ?></td>
                                    <td>
                                        <a href="?page=admin_order_detail&id=<?= $o['id'] ?>" class="btn btn-sm btn-outline-info">Details</a>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
            <?php
            break;

        // ================== ADMIN ORDER DETAIL ==================
        case 'admin_order_detail':
            if (!isAdmin()) redirect('home');
            $id = (int)($_GET['id'] ?? 0);

            $stmt = $pdo->prepare("SELECT o.*, u.name as customer, u.email as customer_email 
                                   FROM orders o 
                                   LEFT JOIN users u ON o.user_id = u.id 
                                   WHERE o.id = ?");
            $stmt->execute([$id]);
            $order = $stmt->fetch();

            if (!$order) {
                setFlash('danger', 'Order not found');
                redirect('admin_orders');
            }

            $stmt = $pdo->prepare("SELECT oi.*, p.name as product_name 
                                   FROM order_items oi 
                                   LEFT JOIN products p ON oi.product_id = p.id 
                                   WHERE oi.order_id = ?");
            $stmt->execute([$id]);
            $items = $stmt->fetchAll();
            ?>
            <div class="row">
                <div class="col-md-3">
                    <div class="admin-sidebar p-0">
                        <div class="p-3 text-white fw-bold border-bottom">Admin Panel</div>
                        <a href="?page=admin_dashboard">Dashboard</a>
                        <a href="?page=admin_categories">Categories</a>
                        <a href="?page=admin_products">Products</a>
                        <a href="?page=admin_orders" class="active">Orders</a>
                        <a href="?page=admin_inventory">Inventory</a>
                        <a href="?page=home">← Back to Shop</a>
                    </div>
                </div>
                <div class="col-md-9">
                    <div class="d-flex justify-content-between align-items-center mb-4">
                        <h2>Order Details</h2>
                        <a href="?page=admin_orders" class="btn btn-secondary">← Back to Orders</a>
                    </div>

                    <div class="row">
                        <div class="col-md-8">
                            <div class="card mb-4">
                                <div class="card-header bg-dark text-white">Order Items</div>
                                <div class="table-responsive">
                                    <table class="table mb-0">
                                        <thead>
                                            <tr>
                                                <th>Product</th>
                                                <th>Price</th>
                                                <th>Qty</th>
                                                <th>Subtotal</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <?php foreach ($items as $item): ?>
                                            <tr>
                                                <td><?= htmlspecialchars($item['product_name'] ?? 'Deleted Product') ?></td>
                                                <td>$<?= number_format($item['price'], 2) ?></td>
                                                <td><?= $item['quantity'] ?></td>
                                                <td>$<?= number_format($item['price'] * $item['quantity'], 2) ?></td>
                                            </tr>
                                            <?php endforeach; ?>
                                        </tbody>
                                        <tfoot>
                                            <tr>
                                                <th colspan="3" class="text-end">Total</th>
                                                <th>$<?= number_format($order['total_amount'], 2) ?></th>
                                            </tr>
                                        </tfoot>
                                    </table>
                                </div>
                            </div>
                        </div>
                        <div class="col-md-4">
                            <div class="card mb-3">
                                <div class="card-header bg-dark text-white">Order Information</div>
                                <div class="card-body">
                                    <p><strong>Order No:</strong><br><?= $order['order_number'] ?></p>
                                    <p><strong>Date:</strong><br><?= date('d M Y H:i', strtotime($order['created_at'])) ?></p>
                                    <p><strong>Status:</strong><br>
                                        <span class="badge bg-<?= $order['status']=='Delivered'?'success':($order['status']=='Cancelled'?'danger':'warning') ?>">
                                            <?= $order['status'] ?>
                                        </span>
                                    </p>
                                </div>
                            </div>
                            <div class="card">
                                <div class="card-header bg-dark text-white">Customer & Shipping</div>
                                <div class="card-body">
                                    <p><strong>Customer:</strong><br><?= htmlspecialchars($order['customer'] ?? 'Guest') ?></p>
                                    <p><strong>Email:</strong><br><?= htmlspecialchars($order['customer_email'] ?? '-') ?></p>
                                    <p><strong>Phone:</strong><br><?= htmlspecialchars($order['phone']) ?></p>
                                    <p><strong>Address:</strong><br><?= nl2br(htmlspecialchars($order['shipping_address'])) ?></p>
                                    <?php if ($order['notes']): ?>
                                        <p><strong>Notes:</strong><br><?= nl2br(htmlspecialchars($order['notes'])) ?></p>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
            <?php
            break;

        // ================== ADMIN INVENTORY ==================
        case 'admin_inventory':
            if (!isAdmin()) redirect('home');
            $products = $pdo->query("SELECT * FROM products ORDER BY stock ASC")->fetchAll();
            ?>
            <div class="row">
                <div class="col-md-3">
                    <div class="admin-sidebar p-0">
                        <div class="p-3 text-white fw-bold border-bottom">Admin Panel</div>
                        <a href="?page=admin_dashboard">Dashboard</a>
                        <a href="?page=admin_categories">Categories</a>
                        <a href="?page=admin_products">Products</a>
                        <a href="?page=admin_orders">Orders</a>
                        <a href="?page=admin_inventory" class="active">Inventory</a>
                        <a href="?page=home">← Back to Shop</a>
                    </div>
                </div>
                <div class="col-md-9">
                    <h2 class="mb-4">Inventory Management</h2>
                    <div class="table-responsive">
                        <table class="table table-bordered bg-white">
                            <thead class="table-dark">
                                <tr>
                                    <th>Product</th>
                                    <th>Current Stock</th>
                                    <th>Min Stock</th>
                                    <th>Status</th>
                                    <th>Action</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($products as $p): ?>
                                <tr class="<?= $p['stock'] <= $p['min_stock'] ? 'table-danger' : '' ?>">
                                    <td><?= htmlspecialchars($p['name']) ?></td>
                                    <td class="fw-bold"><?= $p['stock'] ?></td>
                                    <td><?= $p['min_stock'] ?></td>
                                    <td>
                                        <?php if ($p['stock'] <= $p['min_stock']): ?>
                                            <span class="badge bg-danger">Low Stock</span>
                                        <?php else: ?>
                                            <span class="badge bg-success">OK</span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <a href="?page=admin_products&edit=<?= $p['id'] ?>" class="btn btn-sm btn-warning">Update Stock</a>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
            <?php
            break;

        default:
            echo "<div class='alert alert-warning'>Page not found</div>";
    }
    ?>
</div>

<footer class="bg-dark text-white text-center py-3 mt-5">
    <div class="container">
        <p class="mb-0">© <?= date('Y') ?> Sweet Bakery System • Made with ❤️</p>
    </div>
</footer>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>