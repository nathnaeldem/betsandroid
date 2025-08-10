<?php
header("Content-Type: application/json");
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: POST, GET, OPTIONS, PUT, DELETE"); // Added PUT, DELETE for completeness
header("Access-Control-Allow-Headers: Content-Type, Authorization");

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit();
}

require 'vendor/autoload.php';
use Firebase\JWT\JWT;
use Firebase\JWT\Key;

// --- JWT Configuration ---
$secretKey = 'faec25dba0f91960ba96309f39622702b6a9b5a96eedba789974029c5f3c2eaa3e988a9216e79236e3cf2b5ffc10b831276c4cbc35a88c4a38a9d70aad77343a'; // CHANGE THIS
$algorithm = 'HS256';

// --- Database Configuration ---
$dbHost = 'localhost';
$dbName = 'nyvjzrsb_shopmgmt';
$dbUser = 'nyvjzrsb_shopmgmt';
$dbPass = '69rLztX2x4R6bmPAUbxY';

try {
    $pdo = new PDO("mysql:host=$dbHost;dbname=$dbName;charset=utf8", $dbUser, $dbPass);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
} catch (PDOException $e) {
    http_response_code(500);
    echo json_encode(['message' => 'Database connection failed: ' . $e->getMessage()]);
    exit;
}

// --- Helper Functions ---
function getClientIp() {
    $ip = '';
    if (!empty($_SERVER['HTTP_CLIENT_IP'])) {
        $ip = $_SERVER['HTTP_CLIENT_IP'];
    } elseif (!empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
        $ip = $_SERVER['HTTP_X_FORWARDED_FOR'];
    } else {
        $ip = $_SERVER['REMOTE_ADDR'];
    }
    return filter_var($ip, FILTER_VALIDATE_IP) ? $ip : '';
}

function getUserAgent() {
    return $_SERVER['HTTP_USER_AGENT'] ?? '';
}

function recordActivity($pdo, $userId, $activityType, $description, $organizationId = null) { // Added $organizationId
    $ip = getClientIp();
    $stmt = $pdo->prepare("INSERT INTO user_activity (user_id, activity_type, description, ip_address, organization_id)
                           VALUES (:user_id, :activity_type, :description, :ip_address, :organization_id)");
    $stmt->execute([
        ':user_id' => $userId,
        ':activity_type' => $activityType,
        ':description' => $description,
        ':ip_address' => $ip,
        ':organization_id' => $organizationId
    ]);
}

function recordLoginAttempt($pdo, $username, $success, $organizationId = null) { // Added optional $organizationId
    $ip = getClientIp();
    $userAgent = getUserAgent();

    $stmt = $pdo->prepare("INSERT INTO login_attempts (username, success, ip_address, user_agent, organization_id)
                           VALUES (:username, :success, :ip_address, :user_agent, :organization_id)");
    $stmt->execute([
        ':username' => $username,
        ':success' => $success,
        ':ip_address' => $ip,
        ':user_agent' => $userAgent,
        ':organization_id' => $organizationId
    ]);
}

// Helper functions for charts
function getHourlySales($pdo, $orgId) {
    $today = date('Y-m-d');
    $stmt = $pdo->prepare("SELECT HOUR(t.transaction_date) as hour, 
                          SUM(ti.quantity * ti.unit_price) as total
                          FROM transactions t
                          JOIN transaction_items ti ON t.id = ti.transaction_id
                          WHERE t.organization_id = :org_id
                          AND DATE(t.transaction_date) = :today
                          GROUP BY HOUR(t.transaction_date)
                          ORDER BY hour");
    $stmt->execute([':org_id' => $orgId, ':today' => $today]);
    
    $data = array_fill(0, 24, 0);
    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $hour = (int)$row['hour'];
        $data[$hour] = (float)$row['total'];
    }
    
    return [
        'labels' => range(0, 23),
        'data' => $data
    ];
}

function getDailySales($pdo, $orgId) {
    $startOfWeek = date('Y-m-d', strtotime('monday this week'));
    $endOfWeek = date('Y-m-d', strtotime('sunday this week'));
    
    $stmt = $pdo->prepare("SELECT DAYNAME(t.transaction_date) as day, 
                          SUM(ti.quantity * ti.unit_price) as total
                          FROM transactions t
                          JOIN transaction_items ti ON t.id = ti.transaction_id
                          WHERE t.organization_id = :org_id
                          AND DATE(t.transaction_date) BETWEEN :start AND :end
                          GROUP BY DAYOFWEEK(t.transaction_date), day
                          ORDER BY DAYOFWEEK(t.transaction_date)");
    $stmt->execute([':org_id' => $orgId, ':start' => $startOfWeek, ':end' => $endOfWeek]);
    
    $days = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'];
    $data = array_fill_keys($days, 0);
    
    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $day = $row['day'];
        $data[$day] = (float)$row['total'];
    }
    
    return [
        'labels' => $days,
        'data' => array_values($data)
    ];
}

function getWeeklySales($pdo, $orgId) {
    $startOfMonth = date('Y-m-01');
    $endOfMonth = date('Y-m-t');
    
    $stmt = $pdo->prepare("SELECT WEEK(t.transaction_date, 1) - WEEK(:start, 1) + 1 as week_num,
                          SUM(ti.quantity * ti.unit_price) as total
                          FROM transactions t
                          JOIN transaction_items ti ON t.id = ti.transaction_id
                          WHERE t.organization_id = :org_id
                          AND DATE(t.transaction_date) BETWEEN :start AND :end
                          GROUP BY week_num
                          ORDER BY week_num");
    $stmt->execute([':org_id' => $orgId, ':start' => $startOfMonth, ':end' => $endOfMonth]);
    
    $weeksInMonth = ceil((date('t') + date('w', strtotime($startOfMonth))) / 7);
    $data = array_fill(0, $weeksInMonth, 0);
    
    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $weekIndex = (int)$row['week_num'] - 1;
        if ($weekIndex < count($data)) {
            $data[$weekIndex] = (float)$row['total'];
        }
    }
    
    return [
        'labels' => array_map(fn($w) => "Week $w", range(1, $weeksInMonth)),
        'data' => $data
    ];
}

// --- Main API Handler ---
$input = json_decode(file_get_contents('php://input'), true);
$action = $_GET['action'] ?? ($input['action'] ?? '');
error_log("Raw checkout input: " . print_r($input, true));

// Initialize user and organization variables
$user = null;
$loggedInUserId = null;
$organizationId = null;

// --- Authentication Check for Protected Routes ---
$protectedRoutes = ['addProduct','add_bank_deposit', 'updateProduct', 'updateProductStatus','manageProduct', 'getProducts', 'getProductDetails', 'sellProduct', 'add_spending','add_car_spending','change_password','register_user','create_worker','update_vehicle','get_vehicless','create_vehicle','get_unpaid_workers','get_carwash_spendings',
    'get_vehicles',               // ← make sure this is here
    'create_carwash_transaction',
    'pay_commission',
    'getLowStockProducts', 'updateLowStockThreshold',
    'get_products',
    'delete_worker',
    'create_vehicle',
    'getAnalyticsAndReports',
    'get_carwash_report',
    'get_unpaid_transactions', 'pay_unpaid_amount',
    'update_vehicle','get_commission_summary',
  'get_carwash_transactions',
  'get_paid_commissions',
  'checkout','orderProduct', 'receiveOrder','getNewTransactions', 'payOrderCredit', 'getProductOrders', 'get_daily_sales','get_daily_sales2','checkout2','delete_sale2', 'get_daily_carwash_transactions', 'delete_sale', 'payTransaction', 'get_dashboard_stats', 'get_product_orders', 'get_workers', 'get_workers_with_credit', 'add_worker_credit', 'pay_worker_credit', 'getCategories', 'addCategory', 'updateCategory', 'deleteCategory']; // Added get_workers to protected routes
if (in_array($action, $protectedRoutes)) {
    $authHeader = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
    $token = null;

    if (preg_match('/Bearer\s(\S+)/', $authHeader, $matches)) {
        $token = $matches[1];
    }

    if (!$token) {
        http_response_code(401);
        echo json_encode(['message' => 'No token provided']);
        exit;
    }

    try {
        $decoded = JWT::decode($token, new Key($secretKey, $algorithm));
        // Get user from database to ensure they still exist, are active, and get their organization_id
        $stmt = $pdo->prepare("SELECT id, username, role, is_active, organization_id FROM users WHERE id = :id");
        $stmt->execute([':id' => $decoded->sub]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$user || !$user['is_active']) {
            http_response_code(401);
            echo json_encode(['message' => 'Invalid or inactive user']);
            exit;
        }
        // Set global user and organization identifiers for protected routes
        $loggedInUserId = $user['id'];
        $organizationId = $user['organization_id']; // Crucial for data scoping

        if (!$organizationId && $action !== 'some_global_admin_action') { // Example for future global admin
             http_response_code(403);
             echo json_encode(['message' => 'User not associated with an organization.']);
             exit;
        }

    } catch (Exception $e) {
        http_response_code(401);
        echo json_encode(['message' => 'Invalid token: ' . $e->getMessage()]);
        exit;
    }
}

try {
    switch ($action) {

            case 'get_products':
            try {
                // Verify JWT token and get organization ID
                $token = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
                $token = str_replace('Bearer ', '', $token);
                
                if (empty($token)) {
                    http_response_code(401);
                    echo json_encode(['success' => false, 'message' => 'Authentication required']);
                    exit;
                }
                
                try {
                    $decoded = JWT::decode($token, new Key($secretKey, $algorithm));
                    $organizationId = $decoded->organization_id ?? 0;
                    
                    // Fetch products with their current stock
                    $stmt = $pdo->prepare("
                        SELECT 
                            p.id, 
                            p.name, 
                            p.description,
                            p.import_price,
                            p.selling_price,
                            p.low_stock,
                            COALESCE(SUM(CASE WHEN pi.status = 'in_store' THEN 1 ELSE 0 END), 0) as in_stock
                        FROM products p
                        LEFT JOIN product_inventory pi ON p.id = pi.product_id
                        WHERE p.organization_id = :org_id
                        GROUP BY p.id
                        ORDER BY p.name
                    ");
                    
                    $stmt->execute([':org_id' => $organizationId]);
                    $products = $stmt->fetchAll(PDO::FETCH_ASSOC);
                    
                    // Record activity
                    recordActivity($pdo, $decoded->user_id ?? 0, 'view_products', 'Viewed product list', $organizationId);
                    
                    echo json_encode([
                        'success' => true,
                        'products' => $products
                    ]);
                    
                } catch (Exception $e) {
                    http_response_code(401);
                    echo json_encode(['success' => false, 'message' => 'Invalid token']);
                }
                
            } catch (Exception $e) {
                http_response_code(500);
                echo json_encode([
                    'success' => false,
                    'message' => 'Error fetching products: ' . $e->getMessage()
                ]);
            }
            break; case 'getLowStockProducts':
            try {
                $stmt = $pdo->prepare("
                    SELECT p.*, 
                           (SELECT COUNT(*) FROM product_inventory pi WHERE pi.product_id = p.id AND pi.status = 'in_store') as current_stock
                    FROM products p 
                    WHERE p.organization_id = :org_id
                    AND (p.low_stock > 0) 
                    ORDER BY p.name
                ");
                $stmt->execute([':org_id' => $organizationId]);
                $products = $stmt->fetchAll(PDO::FETCH_ASSOC);
                
                // Calculate which products are below their low stock threshold
                $lowStockProducts = array_filter($products, function($product) {
                    return $product['current_stock'] <= $product['low_stock'];
                });
                
                echo json_encode([
                    'success' => true,
                    'products' => array_values($lowStockProducts)
                ]);
            } catch (PDOException $e) {
                http_response_code(500);
                echo json_encode(['success' => false, 'message' => 'Failed to fetch low stock products: ' . $e->getMessage()]);
            }
            break;
            
        case 'updateLowStockThreshold':
            try {
                // Validate input
                if (empty($input['product_id']) || !isset($input['low_stock'])) {
                    http_response_code(400);
                    echo json_encode(['success' => false, 'message' => 'Product ID and low stock value are required']);
                    exit;
                }
                
                $productId = (int)$input['product_id'];
                $lowStock = (int)$input['low_stock'];
                
                // Verify the product belongs to the organization
                $stmt = $pdo->prepare("SELECT id FROM products WHERE id = :id AND organization_id = :org_id");
                $stmt->execute([':id' => $productId, ':org_id' => $organizationId]);
                
                if ($stmt->rowCount() === 0) {
                    http_response_code(404);
                    echo json_encode(['success' => false, 'message' => 'Product not found']);
                    exit;
                }
                
                // Update the low stock threshold
                $updateStmt = $pdo->prepare("UPDATE products SET low_stock = :low_stock WHERE id = :id");
                $updateStmt->execute([
                    ':low_stock' => $lowStock,
                    ':id' => $productId
                ]);
                
                // Log the activity
                recordActivity($pdo, $loggedInUserId, 'update', "Updated low stock threshold for product #$productId to $lowStock", $organizationId);
                
                echo json_encode([
                    'success' => true,
                    'message' => 'Low stock threshold updated successfully',
                    'product_id' => $productId,
                    'low_stock' => $lowStock
                ]);
                
            } catch (PDOException $e) {
                http_response_code(500);
                echo json_encode(['success' => false, 'message' => 'Failed to update low stock threshold: ' . $e->getMessage()]);
            }
            break;
            
        case 'getProducts':
            // Add low_stock to the SELECT statement
            try {
                $search = isset($_GET['search']) ? "%" . $_GET['search'] . "%" : "%";
                $status = isset($_GET['status']) ? $_GET['status'] : '';
                
                $sql = "SELECT p.*, 
                               (SELECT COUNT(*) FROM product_inventory pi WHERE pi.product_id = p.id AND pi.status = 'in_store') as in_stock
                        FROM products p 
                        WHERE p.organization_id = :org_id 
                        AND (p.name LIKE :search OR p.description LIKE :search)";
                
                $params = [
                    ':org_id' => $organizationId,
                    ':search' => $search
                ];
                
                if (!empty($status)) {
                    $sql .= " AND p.status = :status";
                    $params[':status'] = $status;
                }
                
                $sql .= " ORDER BY p.name";
                
                $stmt = $pdo->prepare($sql);
                $stmt->execute($params);
                
                $products = $stmt->fetchAll(PDO::FETCH_ASSOC);
                
                // Add low_stock_alert flag
                $products = array_map(function($product) {
                    $product['low_stock_alert'] = ($product['low_stock'] > 0 && $product['in_stock'] <= $product['low_stock']);
                    return $product;
                }, $products);
                
                echo json_encode(['success' => true, 'products' => $products]);
                
            } catch (PDOException $e) {
                http_response_code(500);
                echo json_encode(['success' => false, 'message' => 'Failed to fetch products: ' . $e->getMessage()]);
            }
            break;

           case 'getCategories':
            try {
                $stmt = $pdo->prepare("SELECT * FROM categories WHERE organization_id = :org_id OR organization_id IS NULL ORDER BY name");
                $stmt->execute([':org_id' => $organizationId]);
                $categories = $stmt->fetchAll(PDO::FETCH_ASSOC);
                
                echo json_encode([
                    'success' => true,
                    'data' => $categories
                ]);
            } catch (Exception $e) {
                http_response_code(500);
                echo json_encode([
                    'success' => false,
                    'message' => 'Failed to fetch categories: ' . $e->getMessage()
                ]);
            }
            break;
            
        case 'addCategory':
            try {
                if (empty($input['name'])) {
                    throw new Exception('Category name is required');
                }
                
                $stmt = $pdo->prepare("INSERT INTO categories (name, description, organization_id) VALUES (:name, :description, :org_id)");
                $result = $stmt->execute([
                    ':name' => $input['name'],
                    ':description' => $input['description'] ?? null,
                    ':org_id' => $organizationId
                ]);
                
                if ($result) {
                    $categoryId = $pdo->lastInsertId();
                    $stmt = $pdo->prepare("SELECT * FROM categories WHERE id = ?");
                    $stmt->execute([$categoryId]);
                    $category = $stmt->fetch(PDO::FETCH_ASSOC);
                    
                    recordActivity($pdo, $loggedInUserId, 'add_category', 'Added new category: ' . $input['name'], $organizationId);
                    
                    echo json_encode([
                        'success' => true,
                        'message' => 'Category added successfully',
                        'data' => $category
                    ]);
                } else {
                    throw new Exception('Failed to add category');
                }
            } catch (Exception $e) {
                http_response_code(500);
                echo json_encode([
                    'success' => false,
                    'message' => $e->getCode() == 23000 ? 'Category with this name already exists' : $e->getMessage()
                ]);
            }
            break;
            
        case 'updateCategory':
            try {
                if (empty($input['id']) || empty($input['name'])) {
                    throw new Exception('Category ID and name are required');
                }
                
                // Check if category exists and belongs to the organization
                $checkStmt = $pdo->prepare("SELECT id FROM categories WHERE id = :id AND (organization_id = :org_id OR organization_id IS NULL)");
                $checkStmt->execute([':id' => $input['id'], ':org_id' => $organizationId]);
                
                if ($checkStmt->rowCount() === 0) {
                    throw new Exception('Category not found or access denied');
                }
                
                $stmt = $pdo->prepare("UPDATE categories SET name = :name, description = :description, updated_at = NOW() WHERE id = :id");
                $result = $stmt->execute([
                    ':id' => $input['id'],
                    ':name' => $input['name'],
                    ':description' => $input['description'] ?? null
                ]);
                
                if ($result) {
                    recordActivity($pdo, $loggedInUserId, 'update_category', 'Updated category: ' . $input['name'], $organizationId);
                    
                    echo json_encode([
                        'success' => true,
                        'message' => 'Category updated successfully'
                    ]);
                } else {
                    throw new Exception('Failed to update category');
                }
            } catch (Exception $e) {
                http_response_code(500);
                echo json_encode([
                    'success' => false,
                    'message' => $e->getMessage()
                ]);
            }
            break;
            
        case 'deleteCategory':
            try {
                if (empty($input['id'])) {
                    throw new Exception('Category ID is required');
                }
                
                // Check if category exists and belongs to the organization
                $checkStmt = $pdo->prepare("SELECT id, name FROM categories WHERE id = :id AND (organization_id = :org_id OR organization_id IS NULL)");
                $checkStmt->execute([':id' => $input['id'], ':org_id' => $organizationId]);
                $category = $checkStmt->fetch(PDO::FETCH_ASSOC);
                
                if (!$category) {
                    throw new Exception('Category not found or access denied');
                }
                
                // Check if category is in use
                $inUseStmt = $pdo->prepare("SELECT COUNT(*) as count FROM products WHERE category_id = :category_id");
                $inUseStmt->execute([':category_id' => $input['id']]);
                $inUse = $inUseStmt->fetch(PDO::FETCH_ASSOC);
                
                if ($inUse['count'] > 0) {
                    throw new Exception('Cannot delete category: it is being used by one or more products');
                }
                
                $stmt = $pdo->prepare("DELETE FROM categories WHERE id = :id");
                $result = $stmt->execute([':id' => $input['id']]);
                
                if ($result) {
                    recordActivity($pdo, $loggedInUserId, 'delete_category', 'Deleted category: ' . $category['name'], $organizationId);
                    
                    echo json_encode([
                        'success' => true,
                        'message' => 'Category deleted successfully'
                    ]);
                } else {
                    throw new Exception('Failed to delete category');
                }
            } catch (Exception $e) {
                http_response_code(500);
                echo json_encode([
                    'success' => false,
                    'message' => $e->getMessage()
                ]);
            }
            break;




        case 'login':
            if (empty($input['username']) || empty($input['password'])) {
                http_response_code(400);
                echo json_encode(['message' => 'Username and password are required']);
                exit;
            }

            $username = trim($input['username']);
            $password = $input['password'];

            // Fetch user including organization_id
            $stmt = $pdo->prepare("SELECT id, username, password, role, is_active, organization_id FROM users WHERE username = :username");
            $stmt->execute([':username' => $username]);
            $loginUser = $stmt->fetch(PDO::FETCH_ASSOC); // Renamed to loginUser to avoid conflict with global $user

            if (!$loginUser || !password_verify($password, $loginUser['password'])) {
                recordLoginAttempt($pdo, $username, 0); // Org ID might not be known here yet
                http_response_code(401);
                echo json_encode(['message' => 'Invalid username or password']);
                exit;
            }

            if (!$loginUser['is_active']) {
                recordLoginAttempt($pdo, $username, 0, $loginUser['organization_id'] ?? null);
                http_response_code(403);
                echo json_encode(['message' => 'Account is deactivated']);
                exit;
            }
            
            if (empty($loginUser['organization_id'])) {
                recordLoginAttempt($pdo, $username, 0, $loginUser['organization_id'] ?? null);
                http_response_code(403); // Or a different code indicating setup is needed
                echo json_encode(['message' => 'User is not associated with an organization. Login denied.']);
                exit;
            }


            $payload = [
                'sub' => $loginUser['id'],
                'username' => $loginUser['username'],
                'role' => $loginUser['role'],
                'organization_id' => $loginUser['organization_id'], // Include organization_id
                'iat' => time(),
                'exp' => time() + (60 * 60 * 24 * 7) // 1 week expiration
            ];
            $token = JWT::encode($payload, $secretKey, $algorithm);

            recordLoginAttempt($pdo, $username, 1, $loginUser['organization_id']);
            recordActivity($pdo, $loginUser['id'], 'login', 'User logged in', $loginUser['organization_id']);

            $stmt = $pdo->prepare("UPDATE users SET last_login = NOW() WHERE id = :id");
            $stmt->execute([':id' => $loginUser['id']]);

            http_response_code(200);
            echo json_encode([
                'message' => 'Login successful',
                'user' => [
                    'id' => $loginUser['id'],
                    'username' => $loginUser['username'],
                    'role' => $loginUser['role'],
                    'organization_id' => $loginUser['organization_id'] // Include organization_id in response
                ],
                'token' => $token
            ]);
            break;

       case 'register':
    // 1) Required fields
    $required = ['username', 'email', 'password'];
    foreach ($required as $field) {
        if (empty($input[$field])) {
            http_response_code(400);
            echo json_encode(['message' => "$field is required"]);
            exit;
        }
    }

    $username = trim($input['username']);
    $email    = filter_var(trim($input['email']), FILTER_SANITIZE_EMAIL);
    $password = $input['password'];

    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        http_response_code(400);
        echo json_encode(['message' => 'Invalid email format']);
        exit;
    }

    // 2) Make sure username/email aren't already taken
    $stmt = $pdo->prepare("SELECT id FROM users WHERE username = :username OR email = :email");
    $stmt->execute([':username' => $username, ':email' => $email]);
    if ($stmt->fetch()) {
        http_response_code(409);
        echo json_encode(['message' => 'Username or email already exists']);
        exit;
    }

    // 3) Begin a transaction so that org + user either both succeed or both roll back
    $pdo->beginTransaction();
    try {
        // 4) If no organization_id provided, create a new org
        if (empty($input['organization_id'])) {
            // make sure they gave us a name for the new org
            if (empty($input['organization_name'])) {
                throw new Exception('organization_name is required when organization_id is empty');
            }
            $orgName = trim($input['organization_name']);
            
            // Insert new organization
            $orgStmt = $pdo->prepare(
                "INSERT INTO organizations (name, created_at) 
                 VALUES (:name, NOW())"
            );
            $orgStmt->execute([':name' => $orgName]);
            $organizationId = $pdo->lastInsertId();
        } else {
            // or use the one they gave us
            $organizationId = (int) $input['organization_id'];
        }

        // 5) Create the new user
        $hashedPassword = password_hash($password, PASSWORD_DEFAULT);
        $userStmt = $pdo->prepare(
            "INSERT INTO users 
                (username, email, password, organization_id, role, is_active, created_at) 
             VALUES 
                (:username, :email, :password, :org_id, :role, 1, NOW())"
        );
        $userStmt->execute([
            ':username' => $username,
            ':email'    => $email,
            ':password' => $hashedPassword,
            ':org_id'   => $organizationId,
            ':role'     => 'admin'   // first user becomes the org admin
        ]);
        $newUserId = $pdo->lastInsertId();

        // 6) Set the owner_user_id on the org if we just created it
        if (empty($input['organization_id'])) {
            $updateOrg = $pdo->prepare(
                "UPDATE organizations 
                    SET owner_user_id = :owner_id 
                  WHERE id = :org_id"
            );
            $updateOrg->execute([
                ':owner_id' => $newUserId,
                ':org_id'   => $organizationId
            ]);
        }

        // 7) Record activity and commit
        recordActivity($pdo, $newUserId, 'registration', "User registered", $organizationId);
        $pdo->commit();

        http_response_code(201);
        echo json_encode(['message' => 'User and organization registered successfully']);
    } catch (Exception $e) {
        $pdo->rollBack();
        http_response_code(500);
        echo json_encode(['message' => 'Registration failed: ' . $e->getMessage()]);
    }
    break;

        case 'reset':
            // ... (No direct organization_id change here unless for activity logging)
            if (empty($input['email'])) {
                http_response_code(400);
                echo json_encode(['message' => 'Email is required']);
                exit;
            }
            $email = filter_var(trim($input['email']), FILTER_SANITIZE_EMAIL);
            $stmt = $pdo->prepare("SELECT id, organization_id FROM users WHERE email = :email"); // Fetch org_id if exists
            $stmt->execute([':email' => $email]);
            $resetUser = $stmt->fetch(PDO::FETCH_ASSOC);

            if ($resetUser) {
                $token = bin2hex(random_bytes(32));
                $tokenHash = hash('sha256', $token);
                $expiry = date('Y-m-d H:i:s', time() + 3600);

                $stmt = $pdo->prepare("INSERT INTO password_reset_tokens (user_id, token_hash, expiry)
                                       VALUES (:user_id, :token_hash, :expiry)");
                $stmt->execute([
                    ':user_id' => $resetUser['id'],
                    ':token_hash' => $tokenHash,
                    ':expiry' => $expiry
                ]);
                recordActivity($pdo, $resetUser['id'], 'password_reset_request', 'Password reset requested', $resetUser['organization_id']);
            }
            http_response_code(200);
            echo json_encode(['message' => 'If the email exists, a reset link has been sent']);
            break;

     
            case 'getLowStockProducts':
                try {
                    $stmt = $pdo->prepare("
                        SELECT p.*, 
                               (SELECT COUNT(*) FROM product_inventory pi WHERE pi.product_id = p.id AND pi.status = 'in_store') as current_stock
                        FROM products p 
                        WHERE p.organization_id = :org_id
                        AND (p.low_stock > 0) 
                        ORDER BY p.name
                    ");
                    $stmt->execute([':org_id' => $organizationId]);
                    $products = $stmt->fetchAll(PDO::FETCH_ASSOC);
                    
                    // Calculate which products are below their low stock threshold
                    $lowStockProducts = array_filter($products, function($product) {
                        return $product['current_stock'] <= $product['low_stock'];
                    });
                    
                    echo json_encode([
                        'success' => true,
                        'products' => array_values($lowStockProducts)
                    ]);
                } catch (PDOException $e) {
                    http_response_code(500);
                    echo json_encode(['success' => false, 'message' => 'Failed to fetch low stock products: ' . $e->getMessage()]);
                }
                break;

    default:
        http_response_code(400);
        echo json_encode([
            'success' => false,
            'message' => 'Unknown action.'
        ]);
    }
} catch (Exception $e) {
    // General error logging
    error_log("Server Error: " . $e->getMessage() . " in action: " . $action); // Log to server error log
    http_response_code(500);
    echo json_encode(['message' => 'Server error: ' . $e->getMessage()]);
}
?>
