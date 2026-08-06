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
$dbName = 'shopmgmt';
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
$protectedRoutes = ['get_paid_credit_history','record_credit_paymen','get_unpaid_credits','addProduct','add_bank_deposit', 'updateProduct', 'updateProductStatus','manageProduct', 'getProducts', 'getProductDetails', 'sellProduct', 'add_spending','add_car_spending','change_password','register_user','create_worker','update_vehicle','get_vehicless','create_vehicle','get_unpaid_workers','get_carwash_spendings','get_users','delete_user','create_note','get_notes','update_note','delete_note',
    'get_vehicles',
    'update_payment_method',               // ← make sure this is here
    'create_carwash_transaction',
    'pay_commission',
    'getLowStockProducts', 'updateLowStockThreshold',
    'get_products',
    'getProductsLowStock',
    'getLowStockProductsWithCategories',
    'delete_worker',
    'create_vehicle',
    'deleteProduct',
    'getAnalyticsAndReports',
    'get_carwash_report',
    'get_unpaid_transactions', 'pay_unpaid_amount',
    'update_vehicle','get_commission_summary',
  'get_carwash_transactions',
  'get_paid_commissions', 'get_organization_users', 'change_user_password',
  'checkout','orderProduct', 'receiveOrder','getNewTransactions', 'payOrderCredit', 'getProductOrders', 'get_daily_sales','get_daily_sales2','checkout2','delete_sale2', 'get_daily_carwash_transactions', 'delete_carwash_transaction', 'delete_sale', 'payTransaction', 'get_dashboard_stats', 'get_product_orders', 'get_workers', 'get_workers_with_credit', 'add_worker_credit', 'pay_worker_credit', 'getCategories', 'addCategory', 'updateCategory', 'deleteCategory', 'deleteOrder']; // Added get_workers to protected routes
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



case 'getLowStockProductsWithCategories':
    try {
        $categoryId = isset($input['category_id']) ? (int)$input['category_id'] : null;
        
        $sql = "SELECT p.*, 
                       COALESCE((SELECT SUM(pi.quantity) FROM product_inventory pi 
                               WHERE pi.product_id = p.id), 0) as current_stock,
                       c.name as category_name
                FROM products p 
                LEFT JOIN categories c ON p.category_id = c.id
                WHERE p.organization_id = :org_id
                AND (p.low_stock > 0)";
                
        $params = [':org_id' => $organizationId];
        
        if ($categoryId) {
            $sql .= " AND p.category_id = :category_id";
            $params[':category_id'] = $categoryId;
        }
        
        $sql .= " ORDER BY p.name";
        
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $products = $stmt->fetchAll(PDO::FETCH_ASSOC);
        
        // Filter low stock items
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



 case 'getProductsLowStock':
            // Add low_stock to the SELECT statement
            try {
                $search = isset($_GET['search']) ? "%" . $_GET['search'] . "%" : "%";
                $status = isset($_GET['status']) ? $_GET['status'] : '';
                
                $sql = "SELECT p.*, 
                               COALESCE(pi.quantity, 0) as in_stock
                        FROM products p 
                        LEFT JOIN product_inventory pi ON p.id = pi.product_id AND pi.status = 'in_store'
                        WHERE p.organization_id = :org_id 
                        AND (p.name LIKE :search OR p.description LIKE :search)
                        GROUP BY p.id";
                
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
            
        // case 'getProducts':
        //     // Add low_stock to the SELECT statement
        //     try {
        //         $search = isset($_GET['search']) ? "%" . $_GET['search'] . "%" : "%";
        //         $status = isset($_GET['status']) ? $_GET['status'] : '';
                
        //         $sql = "SELECT p.*, 
        //                        (SELECT COUNT(*) FROM product_inventory pi WHERE pi.product_id = p.id AND pi.status = 'in_store') as in_stock
        //                 FROM products p 
        //                 WHERE p.organization_id = :org_id 
        //                 AND (p.name LIKE :search OR p.description LIKE :search)";
                
        //         $params = [
        //             ':org_id' => $organizationId,
        //             ':search' => $search
        //         ];
                
        //         if (!empty($status)) {
        //             $sql .= " AND p.status = :status";
        //             $params[':status'] = $status;
        //         }
                
        //         $sql .= " ORDER BY p.name";
                
        //         $stmt = $pdo->prepare($sql);
        //         $stmt->execute($params);
                
        //         $products = $stmt->fetchAll(PDO::FETCH_ASSOC);
                
        //         // Add low_stock_alert flag
        //         $products = array_map(function($product) {
        //             $product['low_stock_alert'] = ($product['low_stock'] > 0 && $product['in_stock'] <= $product['low_stock']);
        //             return $product;
        //         }, $products);
                
        //         echo json_encode(['success' => true, 'products' => $products]);
                
        //     } catch (PDOException $e) {
        //         http_response_code(500);
        //         echo json_encode(['success' => false, 'message' => 'Failed to fetch products: ' . $e->getMessage()]);
        //     }
        //     break;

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

     


// Replace the existing 'getAnalyticsAndReports' case with this updated version
case 'getAnalyticsAndReports':
    try {
        $startDate = $_GET['start_date'] ?? date('Y-m-01');
        $endDate   = $_GET['end_date']   ?? date('Y-m-t');

        // 1) Fetch raw sales + import_price
        $salesStmt = $pdo->prepare("
            SELECT t.*, ti.product_id, ti.quantity, ti.unit_price,
                   p.name AS product_name, p.category, p.import_price,
                   (ti.quantity * ti.unit_price) AS item_total
            FROM transactions t
            JOIN transaction_items ti ON t.id = ti.transaction_id
            JOIN products p ON ti.product_id = p.id
            LEFT JOIN transaction_payments tp ON t.id = tp.transaction_id
            WHERE t.organization_id = :org_id
              AND DATE(t.transaction_date) BETWEEN :start_date AND :end_date
              AND tp.id IS NULL  -- Exclude transactions that have payments
        ");
        $salesStmt->execute([
            ':org_id'     => $organizationId,
            ':start_date' => $startDate,
            ':end_date'   => $endDate
        ]);
        $salesData = $salesStmt->fetchAll(PDO::FETCH_ASSOC);

        // 2) Group into transactions and compute per-item unpaid/paid & profit
        $transactions   = [];
        $processedSales = [];

        foreach ($salesData as $sale) {
            $tid = $sale['id'];
            if (!isset($transactions[$tid])) {
                $transactions[$tid] = [
                    'items'          => [],
                    'total'          => 0,
                    'unpaid'         => (float)$sale['unpaid_amount'],
                    'cash_amount'    => (float)($sale['cash_amount'] ?? 0),
                    'bank_amount'    => (float)($sale['bank_amount'] ?? 0),
                    'bank_name'      => $sale['bank_name'] ?? null,
                    'payment_method' => $sale['payment_method'] ?? 'cash',
                ];
            }
            $transactions[$tid]['items'][] = $sale;
            $transactions[$tid]['total']  += $sale['item_total'];
        }

        foreach ($transactions as &$tx) {
            $unpaidTotal      = $tx['unpaid'];
            $transactionTotal = $tx['total'];
            $cashAmount       = $tx['cash_amount'];
            $bankAmount       = $tx['bank_amount'];
            $bankName         = $tx['bank_name'];
            $pmethod          = strtolower($tx['payment_method']);

            foreach ($tx['items'] as &$item) {
                $itemTotal = $item['item_total'];
                $share     = $transactionTotal > 0 ? ($itemTotal / $transactionTotal) : 0;

                $itemUnpaid = $unpaidTotal * $share;
                $itemPaid   = $itemTotal - $itemUnpaid;

                $importPrice     = (float)($item['import_price'] ?? 0);
                $itemProfit      = ($item['unit_price'] - $importPrice) * $item['quantity'];

                $item['item_unpaid'] = $itemUnpaid;
                $item['item_paid']   = $itemPaid;
                $item['item_profit'] = $itemProfit;

                if ($pmethod === 'partial') {
                    $paidPortion       = $transactionTotal - $unpaidTotal;
                    $item['item_cash'] = $paidPortion > 0
                        ? ($cashAmount / $paidPortion) * $itemPaid
                        : 0;
                    $item['item_bank'] = $paidPortion > 0
                        ? ($bankAmount / $paidPortion) * $itemPaid
                        : 0;
                }

                $processedSales[] = $item;
            }
            unset($item);
        }
        unset($tx);

        $salesData = $processedSales;

        // 3) Fetch expenses (only spendings, no product_orders)
        $expenseStmt = $pdo->prepare("
            SELECT
                'spending' AS type,
                id,
                amount,
                category,
                reason,
                transaction_date AS date,
                payment_method,
                bank_name
            FROM spendings
            WHERE organization_id = :org_id
              AND DATE(transaction_date) BETWEEN :start_date AND :end_date
            ORDER BY date DESC
        ");
        $expenseStmt->execute([
            ':org_id'     => $organizationId,
            ':start_date' => $startDate,
            ':end_date'   => $endDate
        ]);
        $expensesData = $expenseStmt->fetchAll(PDO::FETCH_ASSOC);

        // 4) Fetch deposits
        $depositStmt = $pdo->prepare("
            SELECT * FROM bank_deposits
            WHERE organization_id = :org_id
              AND DATE(deposit_date) BETWEEN :start_date AND :end_date
            ORDER BY deposit_date DESC
        ");
        $depositStmt->execute([
            ':org_id'     => $organizationId,
            ':start_date' => $startDate,
            ':end_date'   => $endDate
        ]);
        $depositsData = $depositStmt->fetchAll(PDO::FETCH_ASSOC);

        // 5) Fetch payment records
        $paymentStmt = $pdo->prepare("
            SELECT 
                tp.id, tp.transaction_id, tp.payment_amount, tp.payment_method,
                tp.bank_name, tp.created_at, t.customer_name
            FROM transaction_payments tp
            JOIN transactions t ON tp.transaction_id = t.id
            WHERE tp.organization_id = :org_id
              AND DATE(tp.created_at) BETWEEN :start_date AND :end_date
            ORDER BY tp.created_at DESC
        ");
        $paymentStmt->execute([
            ':org_id'     => $organizationId,
            ':start_date' => $startDate,
            ':end_date'   => $endDate
        ]);
        $paymentRecords = $paymentStmt->fetchAll(PDO::FETCH_ASSOC);

        // 6) Initialize summary
        $summary = [
            'total_sales'           => 0,
            'total_profit'          => 0,
            'total_expenses'        => 0,
            'net_income'            => 0,
            'bank_balances'         => [],
            'cash_balance'          => 0,
            'category_sales'        => [],
            'category_profit'       => [],
            'cash_balance_details'  => [],
            'bank_balance_details'  => [],
            'partial_payments'      => [
                'total_cash' => 0,
                'total_bank' => 0
            ],
        ];
        $banks = ['CBE','Awash','Dashen','Abyssinia','Birhan','Telebirr'];
        foreach ($banks as $b) {
            $summary['bank_balances'][$b] = 0;
            $summary['bank_balance_details'][$b] = [];
        }

        // 7) Build sales & balances (grouped by transaction)
        foreach ($transactions as $tid => $tx) {
            $txTotal      = (float)$tx['total'];
            $pmethod      = strtolower(trim($tx['payment_method']));
            $bname        = $tx['bank_name'];
            $customerName = $tx['items'][0]['customer_name'] ?? 'N/A';
            $txTime       = date('H:i', strtotime($tx['items'][0]['transaction_date']));

            foreach ($tx['items'] as $item) {
                $fullAmount = (float)$item['item_total'];
                $profit     = (float)$item['item_profit'];
                $cat        = $item['category'] ?: 'Uncategorized';

                $summary['total_sales']            += $fullAmount;
                $summary['category_sales'][$cat]   = ($summary['category_sales'][$cat]  ?? 0) + $fullAmount;
                $summary['total_profit']           += $profit;
                $summary['category_profit'][$cat]  = ($summary['category_profit'][$cat] ?? 0) + $profit;
            }

            if ($pmethod === 'cash') {
                $summary['cash_balance'] += $txTotal;
            }
            elseif ($pmethod === 'bank' && isset($summary['bank_balances'][$bname])) {
                $summary['bank_balances'][$bname] += $txTotal;
                $summary['bank_balance_details'][$bname][] = ['description' => "(+) " . number_format($txTotal, 2) . " - Sale to " . $customerName, 'time' => $txTime];
            }
            elseif ($pmethod === 'partial') {
                $cash_part = $tx['cash_amount'] ?? 0;
                $bank_part = $tx['bank_amount'] ?? 0;
                $summary['cash_balance']                  += $cash_part;
                $summary['bank_balances'][$bname]         += $bank_part;
                $summary['partial_payments']['total_cash'] += $cash_part;
                $summary['partial_payments']['total_bank'] += $bank_part;
                if ($bank_part > 0) $summary['bank_balance_details'][$bname][] = ['description' => "(+) " . number_format($bank_part, 2) . " - Sale to " . $customerName . " (Partial)", 'time' => $txTime];
            }
            elseif ($pmethod === 'credit') {
                $paidPortion = $txTotal - (float)$tx['unpaid'];
                if ($paidPortion > 0) {
                    if ($bname && isset($summary['bank_balances'][$bname])) {
                        $summary['bank_balances'][$bname] += $paidPortion;
                        $summary['bank_balance_details'][$bname][] = ['description' => "(+) " . number_format($paidPortion, 2) . " - Sale to " . $customerName . " (Initial Credit Payment)", 'time' => $txTime];
                    } else {
                        $summary['cash_balance'] += $paidPortion;
                    }
                }
            }
        }

        // 8) Payment records are NOT added to balances — they settle existing
        //    credit debt already counted in the original sale transaction.
        //    Including them would double-count income across date ranges.

        // 9) Subtract expenses (only spendings)
        foreach ($expensesData as $exp) {
            $amt  = (float)$exp['amount'];
            $desc = "Expense: " . ($exp['reason'] ?: 'spending');
            $summary['total_expenses'] += $amt;
            $expTime = date('H:i', strtotime($exp['date']));
            if ($exp['payment_method'] === 'bank' && isset($summary['bank_balances'][$exp['bank_name']])) {
                $summary['bank_balances'][$exp['bank_name']] -= $amt;
                $summary['bank_balance_details'][$exp['bank_name']][] = ['description' => "(-) " . number_format($amt, 2) . " - " . $desc, 'time' => $expTime];
            }
            elseif ($exp['payment_method'] === 'cash') {
                $summary['cash_balance'] -= $amt;
            }
        }

        // 10) Add deposits
        foreach ($depositsData as $dep) {
            $amt = (float)$dep['amount'];
            $depTime = date('H:i', strtotime($dep['deposit_date']));
            if (isset($summary['bank_balances'][$dep['bank_name']])) {
                $summary['bank_balances'][$dep['bank_name']] += $amt;
                $summary['cash_balance']    -= $amt;
                $summary['bank_balance_details'][$dep['bank_name']][] = ['description' => "(+) " . number_format($amt, 2) . " - Deposit", 'time' => $depTime];
            }
        }

        // 11) Compute net income as cash + sum of all bank balances
        $summary['net_income'] = $summary['cash_balance']
            + array_sum($summary['bank_balances']);

        // 11.5) Add total unpaid amount to summary as total_credit
        $total_credit = 0;
        foreach ($transactions as $tx) {
            $total_credit += (float)($tx['unpaid'] ?? 0);
        }
        $summary['total_credit'] = $total_credit;

        // 11.6) Build category_products breakdown
        $categoryProducts = [];
        foreach ($salesData as $item) {
            $cat   = $item['category'] ?: 'Uncategorized';
            $pname = $item['product_name'] ?? 'Unknown';
            if (!isset($categoryProducts[$cat])) {
                $categoryProducts[$cat] = [
                    'total_sales'  => 0,
                    'total_profit' => 0,
                    'products'     => []
                ];
            }
            if (!isset($categoryProducts[$cat]['products'][$pname])) {
                $categoryProducts[$cat]['products'][$pname] = [
                    'sales'  => 0,
                    'profit' => 0
                ];
            }
            $categoryProducts[$cat]['total_sales']               += (float)$item['item_total'];
            $categoryProducts[$cat]['total_profit']              += (float)$item['item_profit'];
            $categoryProducts[$cat]['products'][$pname]['sales']  += (float)$item['item_total'];
            $categoryProducts[$cat]['products'][$pname]['profit'] += (float)$item['item_profit'];
        }

        // 12) Return everything
        http_response_code(200);
        echo json_encode([
            'success'            => true,
            'summary'            => $summary,
            'sales'              => $salesData,
            'expenses'           => $expensesData,
            'deposits'           => $depositsData,
            'payment_records'    => $paymentRecords,
            'category_products'  => $categoryProducts,
            'start_date'         => $startDate,
            'end_date'           => $endDate
        ]);

    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode([
            'success' => false,
            'message' => 'Error generating report: ' . $e->getMessage()
        ]);
    }
    break;




case 'get_dashboard_stats':
    try {
        error_log('Starting get_dashboard_stats for organization: ' . $organizationId);
        
        // Total Products
        $stmt = $pdo->prepare("SELECT COUNT(*) as total FROM products WHERE organization_id = :org_id");
        $stmt->execute([':org_id' => $organizationId]);
        $totalProducts = $stmt->fetchColumn();

        // Time-specific sales totals
        $today = date('Y-m-d');
        $startOfWeek = date('Y-m-d', strtotime('monday this week'));
        $endOfWeek = date('Y-m-d', strtotime('sunday this week'));
        $startOfMonth = date('Y-m-01');
        $endOfMonth = date('Y-m-t');

        // Today's sales
        $stmt = $pdo->prepare("SELECT SUM(ti.quantity * ti.unit_price) as sales
                              FROM transactions t
                              JOIN transaction_items ti ON t.id = ti.transaction_id
                              WHERE t.organization_id = :org_id
                              AND DATE(t.transaction_date) = :today");
        $stmt->execute([':org_id' => $organizationId, ':today' => $today]);
        $todaySales = $stmt->fetchColumn() ?: 0;

        // This week's sales
        $stmt = $pdo->prepare("SELECT SUM(ti.quantity * ti.unit_price) as sales
                              FROM transactions t
                              JOIN transaction_items ti ON t.id = ti.transaction_id
                              WHERE t.organization_id = :org_id
                              AND DATE(t.transaction_date) BETWEEN :start AND :end");
        $stmt->execute([
            ':org_id' => $organizationId,
            ':start' => $startOfWeek,
            ':end' => $endOfWeek
        ]);
        $weekSales = $stmt->fetchColumn() ?: 0;

        // This month's sales
        $stmt = $pdo->prepare("SELECT SUM(ti.quantity * ti.unit_price) as sales
                              FROM transactions t
                              JOIN transaction_items ti ON t.id = ti.transaction_id
                              WHERE t.organization_id = :org_id
                              AND DATE(t.transaction_date) BETWEEN :start AND :end");
        $stmt->execute([
            ':org_id' => $organizationId,
            ':start' => $startOfMonth,
            ':end' => $endOfMonth
        ]);
        $monthSales = $stmt->fetchColumn() ?: 0;

        // Active Users
        $stmt = $pdo->prepare("SELECT COUNT(*) as active_users FROM users 
                              WHERE organization_id = :org_id AND is_active = 1");
        $stmt->execute([':org_id' => $organizationId]);
        $activeUsers = $stmt->fetchColumn();

        // Low Stock Items
        $stmt = $pdo->prepare("SELECT COUNT(DISTINCT p.id) as low_stock 
                              FROM products p 
                              JOIN product_inventory i ON p.id = i.product_id 
                              WHERE p.organization_id = :org_id 
                              AND i.quantity < 10 
                              AND i.status = 'in_store'");
        $stmt->execute([':org_id' => $organizationId]);
        $lowStockItems = $stmt->fetchColumn();

        // Recent Activities
        $stmt = $pdo->prepare("SELECT activity_type, description, activity_time 
                              FROM user_activity 
                              WHERE organization_id = :org_id 
                              ORDER BY activity_time DESC 
                              LIMIT 5");
        $stmt->execute([':org_id' => $organizationId]);
        $recentActivities = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // Sales charts data
        try {
            $dailyData = getHourlySales($pdo, $organizationId);
            $weeklyData = getDailySales($pdo, $organizationId);
            $monthlyData = getWeeklySales($pdo, $organizationId);
            
            $charts = [
                'daily' => $dailyData,
                'weekly' => $weeklyData,
                'monthly' => $monthlyData
            ];
        } catch (Exception $e) {
            error_log('Error in chart data: ' . $e->getMessage());
            $charts = [
                'daily' => ['labels' => [], 'data' => []],
                'weekly' => ['labels' => [], 'data' => []],
                'monthly' => ['labels' => [], 'data' => []]
            ];
        }

        $response = [
            'success' => true,
            'stats' => [
                'totalProducts' => (int)$totalProducts,
                'todaySales' => (float)$todaySales,
                'weekSales' => (float)$weekSales,
                'monthSales' => (float)$monthSales,
                'activeUsers' => (int)$activeUsers,
                'lowStockItems' => (int)$lowStockItems,
                'recentActivities' => $recentActivities
            ],
            'charts' => $charts
        ];
        
        http_response_code(200);
        echo json_encode($response);
        
    } catch (Exception $e) {
        error_log('Error in get_dashboard_stats: ' . $e->getMessage());
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => 'Error fetching dashboard stats']);
    }
    break;


        case 'add_bank_deposit':
            $data = $input;

            $required_fields = ['user_id', 'organization_id', 'bank_name', 'amount', 'deposit_date'];
            foreach ($required_fields as $field) {
                if (empty($data[$field])) {
                    http_response_code(400);
                    echo json_encode(['success' => false, 'message' => "Missing required field: {$field}"]);
                    exit;
                }
            }

            try {
                $stmt = $pdo->prepare(
                    "INSERT INTO bank_deposits (user_id, organization_id, bank_name, account_number, amount, deposit_date, reference_number, comment, created_at) 
                     VALUES (:user_id, :organization_id, :bank_name, :account_number, :amount, :deposit_date, :reference_number, :comment, NOW())"
                );

                $stmt->execute([
                    ':user_id' => $data['user_id'],
                    ':organization_id' => $data['organization_id'],
                    ':bank_name' => $data['bank_name'],
                    ':account_number' => $data['account_number'] ?? null,
                    ':amount' => $data['amount'],
                    ':deposit_date' => $data['deposit_date'],
                    ':reference_number' => $data['reference_number'] ?? null,
                    ':comment' => $data['comment'] ?? null
                ]);

                echo json_encode(['success' => true, 'message' => 'Bank deposit recorded successfully!']);
            } catch (PDOException $e) {
                http_response_code(500);
                error_log("Bank deposit error: " . $e->getMessage());
                echo json_encode(['success' => false, 'message' => 'Database error: Could not record deposit.']);
            }
            break;

        case 'add_spending':
            // $loggedInUserId and $organizationId are already set from auth check
            $data = $input; // Use $input directly as it's already decoded

            if (!isset($data['amount'], $data['category'], $data['reason'])) {
                echo json_encode(['success' => false, 'message' => 'Missing required fields: amount, category, reason']);
                exit;
            }

            $stmt = $pdo->prepare("INSERT INTO spendings (user_id, amount, category, reason, comment, organization_id, payment_method, bank_name, transaction_date)
                                  VALUES (:user_id, :amount, :category, :reason, :comment, :organization_id, :payment_method, :bank_name, :transaction_date)");
            try {
                $transactionDate = !empty($data['transaction_date']) ? $data['transaction_date'] : date('Y-m-d H:i:s');
                $result = $stmt->execute([
                    ':user_id' => $loggedInUserId, // Use the ID of the authenticated user
                    ':amount' => $data['amount'],
                    ':category' => $data['category'],
                    ':reason' => $data['reason'],
                    ':comment' => $data['comment'] ?? null,
                    ':organization_id' => $organizationId, // Use authenticated user's org ID
                    ':payment_method' => $data['payment_method'] ?? 'cash',
                    ':bank_name' => $data['bank_name'] ?? null,
                    ':transaction_date' => $transactionDate
                ]);

                if ($result) {
                    recordActivity($pdo, $loggedInUserId, 'spending_record',
                                 "Recorded {$data['category']} spending of {$data['amount']}", $organizationId);
                    echo json_encode(['success' => true, 'message' => 'Spending recorded successfully']);
                } else {
                    echo json_encode(['success' => false, 'message' => 'Failed to record spending']);
                }
            } catch (PDOException $e) {
                echo json_encode(['success' => false, 'message' => 'Database error: ' . $e->getMessage()]);
            }
            break;
             case 'add_car_spending':
            // $loggedInUserId and $organizationId are already set from auth check
            $data = $input; // Use $input directly as it's already decoded

            if (!isset($data['amount'], $data['category'], $data['reason'])) {
                echo json_encode(['success' => false, 'message' => 'Missing required fields: amount, category, reason']);
                exit;
            }

            $stmt = $pdo->prepare("INSERT INTO car_spendings (user_id, amount, category, reason, comment, organization_id, payment_method, bank_name)
                                  VALUES (:user_id, :amount, :category, :reason, :comment, :organization_id, :payment_method, :bank_name)");
            try {
                $result = $stmt->execute([
                    ':user_id' => $loggedInUserId, // Use the ID of the authenticated user
                    ':amount' => $data['amount'],
                    ':category' => $data['category'],
                    ':reason' => $data['reason'],
                    ':comment' => $data['comment'] ?? null,
                    ':organization_id' => $organizationId, // Use authenticated user's org ID
                    ':payment_method' => $data['payment_method'] ?? 'cash',
                    ':bank_name' => $data['bank_name'] ?? null
                ]);

                if ($result) {
                    recordActivity($pdo, $loggedInUserId, 'spending_record',
                                 "Recorded {$data['category']} spending of {$data['amount']}", $organizationId);
                    echo json_encode(['success' => true, 'message' => 'Spending recorded successfully']);
                } else {
                    echo json_encode(['success' => false, 'message' => 'Failed to record spending']);
                }
            } catch (PDOException $e) {
                echo json_encode(['success' => false, 'message' => 'Database error: ' . $e->getMessage()]);
            }
            break;

       // ... existing code ...

case 'addProduct':
    // Authorization check
    if ($user['role'] !== 'admin') {
        http_response_code(403);
        echo json_encode(['message' => 'Unauthorized access']);
        exit;
    }
    
    // Required fields (without 'category')
    $required = ['name', 'import_price', 'selling_price', 'quantity', 'status']; 
    foreach ($required as $field) {
        if (!isset($input[$field])) {
            http_response_code(400);
            echo json_encode(['message' => "$field is required"]);
            exit;
        }
    }
    
    // Set default category if not provided
    $category = $input['category'] ?? 'Uncategorized'; // Default: 'Uncategorized'
    
    $pdo->beginTransaction();
    try {
        // Insert into products table
        $stmt = $pdo->prepare("INSERT INTO products (name, description, category, import_price, selling_price, organization_id)
                                VALUES (:name, :description, :category, :import_price, :selling_price, :organization_id)");
        $stmt->execute([
            ':name' => $input['name'],
            ':description' => $input['description'] ?? '',
            ':category' => $category, // Uses input or default
            ':import_price' => $input['import_price'],
            ':selling_price' => $input['selling_price'],
            ':organization_id' => $organizationId
        ]);
        $productId = $pdo->lastInsertId();

        // Insert into inventory
        $stmt = $pdo->prepare("INSERT INTO product_inventory (product_id, quantity, status)
                                VALUES (:product_id, :quantity, :status)");
        $stmt->execute([
            ':product_id' => $productId,
            ':quantity' => $input['quantity'],
            ':status' => $input['status']
        ]);

        $pdo->commit();
        http_response_code(201);
        echo json_encode(['message' => 'Product added successfully', 'product_id' => $productId]);
    } catch (Exception $e) {
        $pdo->rollBack();
        http_response_code(500);
        echo json_encode(['message' => 'Failed to add product: ' . $e->getMessage()]);
    }
    break;

// ... existing code ...

        case 'updateProduct':
            // $loggedInUserId, $organizationId, $user (role) are set
            if ($user['role'] !== 'admin') {
                http_response_code(403);
                echo json_encode(['message' => 'Unauthorized access']);
                exit;
            }
            $required = ['product_id', 'name', 'import_price', 'selling_price', 'quantity', 'status'];
            foreach ($required as $field) {
                if (!isset($input[$field])) {
                    http_response_code(400);
                    echo json_encode(['message' => "$field is required"]);
                    exit;
                }
            }
            $pdo->beginTransaction();
            try {
                // Ensure product belongs to the organization
                $stmt = $pdo->prepare("SELECT id FROM products WHERE id = :product_id AND organization_id = :organization_id");
                $stmt->execute([':product_id' => $input['product_id'], ':organization_id' => $organizationId]);
                if (!$stmt->fetch()) {
                    http_response_code(404);
                    echo json_encode(['message' => 'Product not found or not part of your organization.']);
                    $pdo->rollBack();
                    exit;
                }

                $stmt = $pdo->prepare("UPDATE products SET
                  name = :name, description = :description, import_price = :import_price,category = :category, selling_price = :selling_price
                  WHERE id = :product_id AND organization_id = :organization_id"); // Scoped update
                $stmt->execute([
                  ':name' => $input['name'],
                  ':description' => $input['description'] ?? '',
                  ':import_price' => $input['import_price'],
                  ':category' => $input['category'],
                  ':selling_price' => $input['selling_price'],
                  ':product_id' => $input['product_id'],
                  ':organization_id' => $organizationId
                ]);

                $stmt = $pdo->prepare("UPDATE product_inventory SET
                  quantity = :quantity, status = :status, status_changed_at = NOW()
                  WHERE product_id = :product_id");
                $stmt->execute([
                  ':quantity' => $input['quantity'],
                  ':status' => $input['status'],
                  ':product_id' => $input['product_id']
                ]);
                
                recordActivity($pdo, $loggedInUserId, 'product_update', "Updated product ID: {$input['product_id']}", $organizationId);
                $pdo->commit();
                echo json_encode(['success' => true, 'message' => 'Product updated']);
            } catch (Exception $e) {
                $pdo->rollBack();
                http_response_code(500);
                echo json_encode(['message' => 'Update failed: ' . $e->getMessage()]);
            }
            break;

        case 'updateProductStatus':
             // $loggedInUserId, $organizationId, $user (role) are set
            if ($user['role'] !== 'admin') {
                http_response_code(403);
                echo json_encode(['message' => 'Unauthorized access']);
                exit;
            }
            if (!isset($input['product_id']) || !isset($input['new_status']) || !isset($input['quantity'])) {
                http_response_code(400);
                echo json_encode(['message' => 'Product ID, new status and quantity are required']);
                exit;
            }
             // Ensure product belongs to the organization
            $stmt = $pdo->prepare("SELECT pi.status FROM product_inventory pi JOIN products p ON pi.product_id = p.id WHERE p.id = :product_id AND p.organization_id = :organization_id");
            $stmt->execute([':product_id' => $input['product_id'], ':organization_id' => $organizationId]);
            $currentInventory = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$currentInventory) {
                http_response_code(404);
                echo json_encode(['message' => 'Product not found or not part of your organization.']);
                exit;
            }
            $currentStatus = $currentInventory['status'];

            $pdo->beginTransaction();
            try {
                // Update inventory
                $stmt = $pdo->prepare("UPDATE product_inventory SET status = :status, quantity = :quantity, status_changed_at = NOW()
                                       WHERE product_id = :product_id");
                $stmt->execute([
                    ':status' => $input['new_status'],
                    ':quantity' => $input['quantity'],
                    ':product_id' => $input['product_id']
                ]);

                $stmt = $pdo->prepare("INSERT INTO product_transactions (product_id, quantity, previous_status, new_status, user_id, organization_id)
                                       VALUES (:product_id, :quantity, :previous_status, :new_status, :user_id, :organization_id)");
                $stmt->execute([
                    ':product_id' => $input['product_id'],
                    ':quantity' => $input['quantity'],
                    ':previous_status' => $currentStatus,
                    ':new_status' => $input['new_status'],
                    ':user_id' => $loggedInUserId,
                    ':organization_id' => $organizationId
                ]);
                
                recordActivity($pdo, $loggedInUserId, 'product_status_update', "Updated status for product ID: {$input['product_id']} to {$input['new_status']}", $organizationId);
                $pdo->commit();
                http_response_code(200);
                echo json_encode(['message' => 'Product status updated successfully']);
            } catch (Exception $e) {
                $pdo->rollBack();
                http_response_code(500);
                echo json_encode(['message' => 'Failed to update product status: ' . $e->getMessage()]);
            }
            break;

        case 'deleteProduct':
            // $loggedInUserId, $organizationId, $user (role) are set
            if ($user['role'] !== 'admin') {
                http_response_code(403);
                echo json_encode(['success' => false, 'message' => 'Unauthorized access']);
                exit;
            }
            if (!isset($input['product_id'])) {
                http_response_code(400);
                echo json_encode(['success' => false, 'message' => 'Product ID is required']);
                exit;
            }
            $productIdToDelete = $input['product_id'];
            
            // Start transaction
            $pdo->beginTransaction();
            
            try {
                // 1. First check if the product exists and belongs to the organization
                $stmt = $pdo->prepare("SELECT id, name FROM products WHERE id = :product_id AND organization_id = :organization_id");
                $stmt->execute([':product_id' => $productIdToDelete, ':organization_id' => $organizationId]);
                $product = $stmt->fetch(PDO::FETCH_ASSOC);
                
                if (!$product) {
                    throw new Exception('Product not found or not part of your organization.');
                }
                
                $productName = $product['name'];
                
                // 2. Delete from product_inventory first (has CASCADE on delete)
                $stmt = $pdo->prepare("DELETE FROM product_inventory WHERE product_id = :product_id");
                $stmt->execute([':product_id' => $productIdToDelete]);
                
                // 3. Check for any transactions or sales records (if they exist in your database)
                // This is a safety check - if these tables exist, we should handle them
                $tablesToCheck = [
                    'transaction_items',
                    'sale_items',
                    'order_items',
                    'inventory_transactions',
                    'stock_movements'
                ];
                
                foreach ($tablesToCheck as $table) {
                    try {
                        // Skip if table doesn't exist
                        $checkTable = $pdo->query("SHOW TABLES LIKE '$table'");
                        if ($checkTable->rowCount() > 0) {
                            $stmt = $pdo->prepare("DELETE FROM `$table` WHERE product_id = :product_id");
                            $stmt->execute([':product_id' => $productIdToDelete]);
                        }
                    } catch (Exception $e) {
                        // If table doesn't have product_id column, just continue
                        if (strpos($e->getMessage(), 'Unknown column') === false) {
                            throw $e; // Re-throw if it's a different error
                        }
                    }
                }
                
                // 4. Finally, delete the product
                $stmt = $pdo->prepare("DELETE FROM products WHERE id = :product_id AND organization_id = :organization_id");
                $stmt->execute([
                    ':product_id' => $productIdToDelete,
                    ':organization_id' => $organizationId
                ]);
                
                if ($stmt->rowCount() === 0) {
                    throw new Exception('Failed to delete product. It may have been already deleted.');
                }
                
                // Record the activity
                recordActivity($pdo, $loggedInUserId, 'product_delete', "Deleted product: {$productName} (ID: {$productIdToDelete})", $organizationId);
                $pdo->commit();
                http_response_code(200);
                echo json_encode(['message' => 'Product deleted successfully']);
            } catch (Exception $e) {
                $pdo->rollBack();
                http_response_code(500);
                echo json_encode(['message' => 'Failed to delete product: ' . $e->getMessage()]);
            }
            break;

        case 'getProducts':
            // $organizationId is set
            $stmt = $pdo->prepare("SELECT p.*, pi.quantity, pi.status
                                   FROM products p
                                   JOIN product_inventory pi ON p.id = pi.product_id
                                   WHERE p.organization_id = :organization_id");
            $stmt->execute([':organization_id' => $organizationId]);
            $products = $stmt->fetchAll(PDO::FETCH_ASSOC);
            http_response_code(200);
            echo json_encode(['products' => $products]);
            break;

        case 'getProductDetails':
            // $organizationId is set
            if (!isset($_GET['productId'])) {
                http_response_code(400);
                echo json_encode(['message' => 'Product ID is required']);
                exit;
            }
            $productIdParam = $_GET['productId'];
            $stmt = $pdo->prepare("SELECT p.*, pi.quantity, pi.status
                                   FROM products p
                                   JOIN product_inventory pi ON p.id = pi.product_id
                                   WHERE p.id = :product_id AND p.organization_id = :organization_id");
            $stmt->execute([':product_id' => $productIdParam, ':organization_id' => $organizationId]);
            $product = $stmt->fetch(PDO::FETCH_ASSOC);

            if ($product) {
                http_response_code(200);
                echo json_encode(['product' => $product]);
            } else {
                http_response_code(404);
                echo json_encode(['message' => 'Product not found or not part of your organization.']);
            }
            break;

        case 'sellProduct':
            // $loggedInUserId, $organizationId are set
            $required = ['products', 'payment_method'];
            foreach ($required as $field) {
                if (!isset($input[$field])) {
                    http_response_code(400);
                    echo json_encode(['message' => "$field is required"]);
                    exit;
                }
            }
            
            // Validate products array
            if (!is_array($input['products']) || empty($input['products'])) {
                http_response_code(400);
                echo json_encode(['message' => "Products must be a non-empty array"]);
                exit;
            }
            
            $validMethods = ['cash', 'credit', 'account_transfer'];
            if (!in_array($input['payment_method'], $validMethods)) {
                http_response_code(400);
                echo json_encode(['message' => 'Invalid payment method']);
                exit;
            }

            $pdo->beginTransaction();
            try {
                // Create parent transaction record
                $stmt = $pdo->prepare("
                    INSERT INTO transactions 
                        (user_id, organization_id, payment_method, bank_name, comment, unpaid_amount, customer_name, transaction_date)
                    VALUES 
                        (:user_id, :organization_id, :payment_method, :bank_name, :comment, :unpaid_amount, :customer_name, NOW())
                ");
                $bankName = $input['bank_name'] ?? '';
                $unpaidAmount = $input['unpaid_amount'] ?? 0;
                $customerName = $input['to_whom'] ?? '';
                $stmt->execute([
                    ':user_id' => $loggedInUserId,
                    ':organization_id' => $organizationId,
                    ':payment_method' => $input['payment_method'],
                    ':bank_name' => $bankName,
                    ':comment' => ($input['payment_method'] === 'credit') ? $customerName : ($input['comment'] ?? ''),
                    ':unpaid_amount' => $unpaidAmount,
                    ':customer_name' => $customerName
                ]);
                $transactionId = $pdo->lastInsertId();

                // 2. Process each product
                foreach ($input['products'] as $product) {
                    // Validate product data
                    if (!isset($product['product_id'], $product['quantity_sold'], $product['sold_price'])) {
                        throw new Exception("Each product must have product_id, quantity_sold, and sold_price");
                    }

                    // Get current inventory and verify product belongs to organization
                    $stmt = $pdo->prepare("SELECT pi.quantity, pi.status FROM product_inventory pi
                                           JOIN products p ON pi.product_id = p.id
                                           WHERE pi.product_id = :product_id AND p.organization_id = :organization_id");
                    $stmt->execute([':product_id' => $product['product_id'], ':organization_id' => $organizationId]);
                    $inventory = $stmt->fetch(PDO::FETCH_ASSOC);

                    if (!$inventory) {
                        throw new Exception("Product {$product['product_id']} not found or not part of your organization");
                    }
                    if ($inventory['status'] !== 'in_store') {
                        throw new Exception("Product {$product['product_id']} is not available for sale");
                    }
                    if ($inventory['quantity'] < $product['quantity_sold']) {
                        throw new Exception("Insufficient quantity in stock for product {$product['product_id']}");
                    }

                    // Update inventory
                    $newQuantity = $inventory['quantity'] - $product['quantity_sold'];
                    $newStatus = $newQuantity > 0 ? 'in_store' : 'sold';
                    $stmt = $pdo->prepare("UPDATE product_inventory SET quantity = :quantity, status = :status, status_changed_at = NOW()
                                           WHERE product_id = :product_id");
                    $stmt->execute([
                        ':quantity' => $newQuantity,
                        ':status' => $newStatus,
                        ':product_id' => $product['product_id']
                    ]);

                    // Add to transaction_items
                    $stmt = $pdo->prepare("
                        INSERT INTO transaction_items 
                            (transaction_id, product_id, quantity, unit_price)
                        VALUES 
                            (:transaction_id, :product_id, :quantity, :unit_price)
                    ");
                    $stmt->execute([
                        ':transaction_id' => $transactionId,
                        ':product_id' => $product['product_id'],
                        ':quantity' => $product['quantity_sold'],
                        ':unit_price' => $product['sold_price']
                    ]);

                    // Record in product_transactions (for backward compatibility)
                    $stmt = $pdo->prepare("
                        INSERT INTO product_transactions 
                            (product_id, quantity, previous_status, new_status, user_id, comment, Sold_Price, payment_method, organization_id, bank_name, unpaid_amount) 
                        VALUES 
                            (:product_id, :quantity, :previous_status, :new_status, :user_id, :comment, :sold_price, :payment_method, :organization_id, :bank_name, :unpaid_amount) 
                    ");
                    $stmt->execute([
                        ':product_id' => $product['product_id'],
                        ':quantity' => $product['quantity_sold'],
                        ':previous_status' => 'in_store',
                        ':new_status' => $newStatus,
                        ':user_id' => $loggedInUserId,
                        ':comment' => ($input['payment_method'] === 'credit') ? $customerName : ($input['comment'] ?? ''),
                        ':sold_price' => $product['sold_price'],
                        ':payment_method' => $input['payment_method'],
                        ':organization_id' => $organizationId,
                        ':bank_name' => $bankName,
                        ':unpaid_amount' => $unpaidAmount
                    ]);
                }

                $pdo->commit();
                http_response_code(200);
                echo json_encode(['message' => 'Transaction completed successfully', 'transaction_id' => $transactionId]);
            } catch (Exception $e) {
                $pdo->rollBack();
                http_response_code(500);
                echo json_encode(['message' => 'Transaction failed: ' . $e->getMessage()]);
            }
            break;

      
              // 1) Change own password
        case 'change_password':
            // Ensure both fields are present
            if (empty($input['current_password']) || empty($input['new_password'])) {
                http_response_code(400);
                echo json_encode(['message' => 'Both current_password and new_password are required']);
                exit;
            }

            // Fetch existing hash
            $stmt = $pdo->prepare("SELECT password FROM users WHERE id = :id");
            $stmt->execute([':id' => $loggedInUserId]);
            $userRow = $stmt->fetch(PDO::FETCH_ASSOC);

            // Verify current password
            if (!password_verify($input['current_password'], $userRow['password'])) {
                http_response_code(401);
                echo json_encode(['message' => 'Current password is incorrect']);
                exit;
            }

            // Update to new hash
            $newHash = password_hash($input['new_password'], PASSWORD_DEFAULT);
            $stmt   = $pdo->prepare("UPDATE users SET password = :pw WHERE id = :id");
            $stmt->execute([':pw' => $newHash, ':id' => $loggedInUserId]);

            // Record activity
            recordActivity(
                $pdo,
                $loggedInUserId,
                'password_change',
                'User changed own password',
                $organizationId
            );

            http_response_code(200);
            echo json_encode(['message' => 'Password changed successfully']);
            break;


        // 2) Register a new user under your organization (admin-only)
         case 'register_user':
            // Only admins can create users
            if ($user['role'] !== 'admin') {
                http_response_code(403);
                echo json_encode(['message' => 'Unauthorized: admin role required']);
                exit;
            }

            // Required fields
            foreach (['username','email','password','user_type'] as $f) {
                if (empty($input[$f])) {
                    http_response_code(400);
                    echo json_encode(['message' => "$f is required"]);
                    exit;
                }
            }

            // Sanitize & validate
            $username = trim($input['username']);
            $email    = filter_var(trim($input['email']), FILTER_VALIDATE_EMAIL);
            if (!$email) {
                http_response_code(400);
                echo json_encode(['message' => 'Invalid email format']);
                exit;
            }
            $password = $input['password'];
            $userType = trim($input['user_type']);
            
            // Validate user type
            if (!in_array($userType, ['admin', 'user', 'worker'])) {
                http_response_code(400);
                echo json_encode(['message' => 'Invalid user type. Must be admin, user, or worker']);
                exit;
            }

            // Check for duplicate username/email within same org
            $stmt = $pdo->prepare(
                "SELECT id FROM users
                 WHERE (username = :u OR email = :e)
                   AND organization_id = :orgId"
            );
            $stmt->execute([
                ':u'     => $username,
                ':e'     => $email,
                ':orgId' => $organizationId,
            ]);
            if ($stmt->fetch()) {
                http_response_code(409);
                echo json_encode(['message' => 'Username or email already exists in your organization']);
                exit;
            }

            // Insert new user
            $hash = password_hash($password, PASSWORD_DEFAULT);
            $stmt = $pdo->prepare(
                "INSERT INTO users (username, email, password, role, is_active, organization_id)
                 VALUES (:u, :e, :pw, :role, 1, :orgId)"
            );
            $stmt->execute([
                ':u'     => $username,
                ':e'     => $email,
                ':pw'    => $hash,
                ':role'  => $userType,
                ':orgId' => $organizationId,
            ]);

            // Record activity
            $newId = $pdo->lastInsertId();
            recordActivity(
                $pdo,
                $loggedInUserId,
                'user_registration',
                "Admin created user ID {$newId}",
                $organizationId
            );

            http_response_code(201);
            echo json_encode(['message' => 'User registered successfully']);
            break;



case 'create_worker':
            // validate
            if (empty($input['name'])) {
                http_response_code(400);
                echo json_encode([
                    'success' => false,
                    'message' => 'Worker name is required.'
                ]);
                exit;
            }

            // insert
            $stmt = $pdo->prepare("
                INSERT INTO workers (organization_id, name, paid_commission, unpaid_commission)
                VALUES (:org, :name, 0, 0)
            ");
            $stmt->execute([
                ':org'  => $organizationId,
                ':name' => trim($input['name'])
            ]);

            echo json_encode([
                'success' => true,
                'message' => 'Worker created successfully.'
            ]);
            break;

case 'get_unpaid_workers':
        $stmt = $pdo->prepare("
          SELECT id, name, unpaid_commission 
            FROM workers 
           WHERE organization_id = :org 
             AND unpaid_commission >= 0
        ");
        $stmt->execute([':org'=>$organizationId]);
        echo json_encode(['success'=>true,'workers'=>$stmt->fetchAll(PDO::FETCH_ASSOC)]);
        break;

    // 2) List vehicles (includes full and partial tariffs)
    case 'get_vehicless':
        $stmt = $pdo->prepare("
          SELECT id, name, tariff, partial_tariff 
            FROM vehicles 
           WHERE organization_id = :org
        ");
        $stmt->execute([':org'=>$organizationId]);
        echo json_encode(['success'=>true,'vehicles'=>$stmt->fetchAll(PDO::FETCH_ASSOC)]);
        break;

case 'create_vehicle':
    if (empty($input['name']) || !isset($input['tariff'])) {
        http_response_code(400);
        echo json_encode(['success'=>false,'message'=>'Name and tariff required.']);
        exit;
    }
    $stmt = $pdo->prepare("
      INSERT INTO vehicles (organization_id, name, tariff, partial_tariff)
      VALUES (:org, :name, :tariff, :partial_tariff)
    ");
    $stmt->execute([
      ':org'    => $organizationId,
      ':name'   => trim($input['name']),
      ':tariff' => floatval($input['tariff']),
      ':partial_tariff' => floatval($input['partial_tariff'] ?? 0)
    ]);
    echo json_encode(['success'=>true,'message'=>'Vehicle added.']);
    break;

case 'update_vehicle':
    if (empty($input['id']) || empty($input['name']) || !isset($input['tariff'])) {
        http_response_code(400);
        echo json_encode(['success'=>false,'message'=>'ID, name and tariff required.']);
        exit;
    }
    $stmt = $pdo->prepare("
      UPDATE vehicles
      SET name = :name, tariff = :tariff, partial_tariff = :partial_tariff
      WHERE id = :id AND organization_id = :org
    ");
    $stmt->execute([
      ':id'     => intval($input['id']),
      ':org'    => $organizationId,
      ':name'   => trim($input['name']),
      ':tariff' => floatval($input['tariff']),
      ':partial_tariff' => floatval($input['partial_tariff'] ?? 0)
    ]);
    echo json_encode(['success'=>true,'message'=>'Vehicle updated.']);
    break;

case 'get_workers':
            // Debug: Log the organization ID being used
            error_log("Getting workers for organization_id: " . $organizationId);
            
            // First, check if there are any workers in the database at all
            $checkAllWorkers = $pdo->query("SELECT COUNT(*) as count FROM workers")->fetch(PDO::FETCH_ASSOC);
            error_log("Total workers in database: " . $checkAllWorkers['count']);
            
            // Then check for workers in the current organization
            $checkOrgWorkers = $pdo->prepare("SELECT COUNT(*) as count FROM workers WHERE organization_id = :org_id");
            $checkOrgWorkers->execute([':org_id' => $organizationId]);
            $orgWorkerCount = $checkOrgWorkers->fetch(PDO::FETCH_ASSOC);
            error_log("Workers for org {$organizationId}: " . $orgWorkerCount['count']);
            
            // Get the actual workers
            $stmt = $pdo->prepare("
                SELECT id, name, paid_commission, unpaid_commission, credit, created_at, organization_id
                FROM workers 
                WHERE organization_id = :org_id
                ORDER BY name ASC
            
            ");
            $stmt->execute([':org_id' => $organizationId]);
            $workers = $stmt->fetchAll(PDO::FETCH_ASSOC);
            
            // Log the actual query being executed for debugging
            error_log("Workers found for org {$organizationId}: " . count($workers));
            
            // Return only the workers array in the response
            echo json_encode([
                'success' => true, 
                'workers' => $workers
            ]);
            break;

        case 'get_users':
            // Only admins can list users
            if ($user['role'] !== 'admin') {
                http_response_code(403);
                echo json_encode(['success' => false, 'message' => 'Unauthorized: admin role required']);
                exit;
            }

            try {
                $stmt = $pdo->prepare("
                    SELECT id, username, email, role, is_active, created_at
                    FROM users 
                    WHERE organization_id = :org_id
                    ORDER BY username ASC
                ");
                $stmt->execute([':org_id' => $organizationId]);
                $users = $stmt->fetchAll(PDO::FETCH_ASSOC);
                
                echo json_encode([
                    'success' => true, 
                    'users' => $users
                ]);
            } catch (Exception $e) {
                http_response_code(500);
                echo json_encode(['success' => false, 'message' => 'Failed to fetch users: ' . $e->getMessage()]);
            }
            break;

        case 'delete_user':
            // Only admins can delete users
            if ($user['role'] !== 'admin') {
                http_response_code(403);
                echo json_encode(['success' => false, 'message' => 'Unauthorized: admin role required']);
                exit;
            }

            // Required fields
            if (empty($input['user_id'])) {
                http_response_code(400);
                echo json_encode(['success' => false, 'message' => 'User ID is required']);
                exit;
            }

            $userIdToDelete = (int)$input['user_id'];
            
            // Prevent self-deletion
            if ($userIdToDelete === $loggedInUserId) {
                http_response_code(400);
                echo json_encode(['success' => false, 'message' => 'Cannot delete yourself']);
                exit;
            }

            try {
                // Check if user exists and belongs to the same organization
                $stmt = $pdo->prepare("SELECT id, username FROM users WHERE id = :user_id AND organization_id = :org_id");
                $stmt->execute([':user_id' => $userIdToDelete, ':org_id' => $organizationId]);
                $userToDelete = $stmt->fetch(PDO::FETCH_ASSOC);
                
                if (!$userToDelete) {
                    http_response_code(404);
                    echo json_encode(['success' => false, 'message' => 'User not found or not in your organization']);
                    exit;
                }

                // Delete the user
                $stmt = $pdo->prepare("DELETE FROM users WHERE id = :user_id AND organization_id = :org_id");
                $stmt->execute([':user_id' => $userIdToDelete, ':org_id' => $organizationId]);
                
                // Record activity
                recordActivity(
                    $pdo,
                    $loggedInUserId,
                    'user_deletion',
                    "Admin deleted user: {$userToDelete['username']} (ID: {$userIdToDelete})",
                    $organizationId
                );

                echo json_encode(['success' => true, 'message' => 'User deleted successfully']);
            } catch (Exception $e) {
                http_response_code(500);
                echo json_encode(['success' => false, 'message' => 'Failed to delete user: ' . $e->getMessage()]);
            }
            break;

        case 'create_note':
            try {
                // Check if notes table exists, create if it doesn't
                $tableCheck = $pdo->query("SHOW TABLES LIKE 'notes'");
                if ($tableCheck->rowCount() == 0) {
                    $createTableSQL = "
                        CREATE TABLE IF NOT EXISTS notes (
                            id INT AUTO_INCREMENT PRIMARY KEY,
                            title VARCHAR(255) NOT NULL,
                            content TEXT NOT NULL,
                            user_id INT NOT NULL,
                            organization_id INT NOT NULL,
                            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                            is_archived BOOLEAN DEFAULT FALSE,
                            priority ENUM('low', 'medium', 'high') DEFAULT 'medium',
                            tags VARCHAR(500) DEFAULT NULL,
                            INDEX idx_user_org (user_id, organization_id),
                            INDEX idx_created_at (created_at),
                            INDEX idx_priority (priority)
                        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
                    ";
                    $pdo->exec($createTableSQL);
                }

                // Validate required fields
                if (empty($input['title']) || empty($input['content'])) {
                    http_response_code(400);
                    echo json_encode(['success' => false, 'message' => 'Title and content are required']);
                    exit;
                }

                $title = trim($input['title']);
                $content = trim($input['content']);
                $priority = isset($input['priority']) && in_array($input['priority'], ['low', 'medium', 'high']) ? $input['priority'] : 'medium';
                $tags = isset($input['tags']) ? trim($input['tags']) : null;

                // Insert note
                $stmt = $pdo->prepare("
                    INSERT INTO notes (title, content, user_id, organization_id, priority, tags)
                    VALUES (:title, :content, :user_id, :org_id, :priority, :tags)
                ");
                $stmt->execute([
                    ':title' => $title,
                    ':content' => $content,
                    ':user_id' => $loggedInUserId,
                    ':org_id' => $organizationId,
                    ':priority' => $priority,
                    ':tags' => $tags
                ]);

                $noteId = $pdo->lastInsertId();

                // Record activity
                recordActivity(
                    $pdo,
                    $loggedInUserId,
                    'note_created',
                    "Created note: {$title}",
                    $organizationId
                );

                echo json_encode([
                    'success' => true, 
                    'message' => 'Note created successfully',
                    'note_id' => $noteId
                ]);
            } catch (Exception $e) {
                http_response_code(500);
                echo json_encode(['success' => false, 'message' => 'Failed to create note: ' . $e->getMessage()]);
            }
            break;

        case 'get_notes':
            try {
                // Check if notes table exists, create if it doesn't
                $tableCheck = $pdo->query("SHOW TABLES LIKE 'notes'");
                if ($tableCheck->rowCount() == 0) {
                    $createTableSQL = "
                        CREATE TABLE IF NOT EXISTS notes (
                            id INT AUTO_INCREMENT PRIMARY KEY,
                            title VARCHAR(255) NOT NULL,
                            content TEXT NOT NULL,
                            user_id INT NOT NULL,
                            organization_id INT NOT NULL,
                            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                            is_archived BOOLEAN DEFAULT FALSE,
                            priority ENUM('low', 'medium', 'high') DEFAULT 'medium',
                            tags VARCHAR(500) DEFAULT NULL,
                            INDEX idx_user_org (user_id, organization_id),
                            INDEX idx_created_at (created_at),
                            INDEX idx_priority (priority)
                        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
                    ";
                    $pdo->exec($createTableSQL);
                }

                $page = isset($_GET['page']) ? max(1, (int)$_GET['page']) : 1;
                $limit = isset($_GET['limit']) ? min(50, max(1, (int)$_GET['limit'])) : 20;
                $offset = ($page - 1) * $limit;
                $search = isset($_GET['search']) ? trim($_GET['search']) : '';
                $priority = isset($_GET['priority']) && in_array($_GET['priority'], ['low', 'medium', 'high']) ? $_GET['priority'] : '';

                // Build query
                $whereClause = "WHERE n.organization_id = :org_id AND n.is_archived = 0";
                $params = [':org_id' => $organizationId];

                if ($search) {
                    $whereClause .= " AND (n.title LIKE :search OR n.content LIKE :search OR n.tags LIKE :search)";
                    $params[':search'] = "%{$search}%";
                }

                if ($priority) {
                    $whereClause .= " AND n.priority = :priority";
                    $params[':priority'] = $priority;
                }

                // Get total count
                $countStmt = $pdo->prepare("SELECT COUNT(*) as total FROM notes n {$whereClause}");
                $countStmt->execute($params);
                $totalCount = $countStmt->fetch(PDO::FETCH_ASSOC)['total'];

                // Get notes
                $stmt = $pdo->prepare("
                    SELECT n.*, u.username as author_name
                    FROM notes n
                    LEFT JOIN users u ON n.user_id = u.id
                    {$whereClause}
                    ORDER BY n.created_at DESC
                    LIMIT :limit OFFSET :offset
                ");
                
                foreach ($params as $key => $value) {
                    $stmt->bindValue($key, $value);
                }
                $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
                $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
                
                $stmt->execute();
                $notes = $stmt->fetchAll(PDO::FETCH_ASSOC);

                echo json_encode([
                    'success' => true,
                    'notes' => $notes,
                    'pagination' => [
                        'current_page' => $page,
                        'total_pages' => ceil($totalCount / $limit),
                        'total_count' => $totalCount,
                        'per_page' => $limit
                    ]
                ]);
            } catch (Exception $e) {
                http_response_code(500);
                echo json_encode(['success' => false, 'message' => 'Failed to fetch notes: ' . $e->getMessage()]);
            }
            break;

        case 'update_note':
            try {
                if (empty($input['note_id'])) {
                    http_response_code(400);
                    echo json_encode(['success' => false, 'message' => 'Note ID is required']);
                    exit;
                }

                $noteId = (int)$input['note_id'];

                // Check if note exists and belongs to organization
                $checkStmt = $pdo->prepare("SELECT id, title FROM notes WHERE id = :note_id AND organization_id = :org_id");
                $checkStmt->execute([':note_id' => $noteId, ':org_id' => $organizationId]);
                $existingNote = $checkStmt->fetch(PDO::FETCH_ASSOC);

                if (!$existingNote) {
                    http_response_code(404);
                    echo json_encode(['success' => false, 'message' => 'Note not found']);
                    exit;
                }

                // Build update query
                $updateFields = [];
                $params = [':note_id' => $noteId, ':org_id' => $organizationId];

                if (isset($input['title']) && !empty(trim($input['title']))) {
                    $updateFields[] = "title = :title";
                    $params[':title'] = trim($input['title']);
                }

                if (isset($input['content']) && !empty(trim($input['content']))) {
                    $updateFields[] = "content = :content";
                    $params[':content'] = trim($input['content']);
                }

                if (isset($input['priority']) && in_array($input['priority'], ['low', 'medium', 'high'])) {
                    $updateFields[] = "priority = :priority";
                    $params[':priority'] = $input['priority'];
                }

                if (isset($input['tags'])) {
                    $updateFields[] = "tags = :tags";
                    $params[':tags'] = trim($input['tags']);
                }

                if (empty($updateFields)) {
                    http_response_code(400);
                    echo json_encode(['success' => false, 'message' => 'No fields to update']);
                    exit;
                }

                $updateFields[] = "updated_at = NOW()";

                $stmt = $pdo->prepare("
                    UPDATE notes 
                    SET " . implode(', ', $updateFields) . "
                    WHERE id = :note_id AND organization_id = :org_id
                ");
                $stmt->execute($params);

                // Record activity
                recordActivity(
                    $pdo,
                    $loggedInUserId,
                    'note_updated',
                    "Updated note: {$existingNote['title']}",
                    $organizationId
                );

                echo json_encode(['success' => true, 'message' => 'Note updated successfully']);
            } catch (Exception $e) {
                http_response_code(500);
                echo json_encode(['success' => false, 'message' => 'Failed to update note: ' . $e->getMessage()]);
            }
            break;

        case 'delete_note':
            try {
                if (empty($input['note_id'])) {
                    http_response_code(400);
                    echo json_encode(['success' => false, 'message' => 'Note ID is required']);
                    exit;
                }

                $noteId = (int)$input['note_id'];

                // Check if note exists and belongs to organization
                $checkStmt = $pdo->prepare("SELECT id, title FROM notes WHERE id = :note_id AND organization_id = :org_id");
                $checkStmt->execute([':note_id' => $noteId, ':org_id' => $organizationId]);
                $existingNote = $checkStmt->fetch(PDO::FETCH_ASSOC);

                if (!$existingNote) {
                    http_response_code(404);
                    echo json_encode(['success' => false, 'message' => 'Note not found']);
                    exit;
                }

                // Delete note
                $stmt = $pdo->prepare("DELETE FROM notes WHERE id = :note_id AND organization_id = :org_id");
                $stmt->execute([':note_id' => $noteId, ':org_id' => $organizationId]);

                // Record activity
                recordActivity(
                    $pdo,
                    $loggedInUserId,
                    'note_deleted',
                    "Deleted note: {$existingNote['title']}",
                    $organizationId
                );

                echo json_encode(['success' => true, 'message' => 'Note deleted successfully']);
            } catch (Exception $e) {
                http_response_code(500);
                echo json_encode(['success' => false, 'message' => 'Failed to delete note: ' . $e->getMessage()]);
            }
            break;

// case 'get_workers_with_credit':
//             $stmt = $pdo->prepare("
//               SELECT id, name, unpaid_commission 
//                 FROM workers 
//                WHERE organization_id = :org 
//                  AND (unpaid_commission > 0 OR credit > 0)
            
//             ");
//             $stmt->execute([':org' => $organizationId]);
//             $workers = $stmt->fetchAll(PDO::FETCH_ASSOC);
//             echo json_encode(['success' => true, 'workers' => $workers]);
//             break;





    // 2) List vehicles (includes full and partial tariffs)
    case 'get_vehicless':
        $stmt = $pdo->prepare("
          SELECT id, name, tariff, partial_tariff 
            FROM vehicles 
           WHERE organization_id = :org
        ");
        $stmt->execute([':org'=>$organizationId]);
        echo json_encode(['success'=>true,'vehicles'=>$stmt->fetchAll(PDO::FETCH_ASSOC)]);
        break;

    // 3) Record a carwash transaction
      case 'create_carwash_transaction':
                // Frontend payload structure:
                // {
                //   worker_ids: [1, 2, 3],
                //   vehicle_id: 5,
                //   plate_number: 'ABC-123' (mandatory),
                //   wash_type: 'full' | 'partial',
                //   payment_method: 'Cash' | 'Bank' | 'Credit',
                //   bank_name: 'CBE' (for Bank payments or Credit with Bank paid_method),
                //   person_name: 'John Doe' (for Credit only),
                //   unpaid_amount: '150.00' (for Credit only),
                //   paid_method: 'Cash' | 'Bank' (for Credit only),
                //   paid_amount: 200.00 (calculated by frontend for Credit only)
                // }

                // Basic validation
                if (empty($input['worker_ids']) || !is_array($input['worker_ids'])) {
                    http_response_code(400);
                    echo json_encode(['success' => false, 'message' => 'Worker IDs array is required']);
                    exit;
                }
                
                if (empty($input['vehicle_id'])) {
                    http_response_code(400);
                    echo json_encode(['success' => false, 'message' => 'Vehicle ID is required']);
                    exit;
                }
                
                if (empty($input['plate_number']) || !trim($input['plate_number'])) {
                    http_response_code(400);
                    echo json_encode(['success' => false, 'message' => 'Plate number is required']);
                    exit;
                }
                
                if (empty($input['wash_type']) || !in_array($input['wash_type'], ['full', 'partial'])) {
                    http_response_code(400);
                    echo json_encode(['success' => false, 'message' => 'Valid wash type (full/partial) is required']);
                    exit;
                }
                
                if (empty($input['payment_method']) || !in_array($input['payment_method'], ['Cash', 'Bank', 'Credit'])) {
                    http_response_code(400);
                    echo json_encode(['success' => false, 'message' => 'Valid payment method (Cash/Bank/Credit) is required']);
                    exit;
                }

                // Extract and validate data
                $workerIds = array_map('intval', $input['worker_ids']);
                $vehicleId = intval($input['vehicle_id']);
                $plateNumber = trim($input['plate_number']);
                $washType = $input['wash_type'];
                $paymentMethod = $input['payment_method'];
                $bankName = trim($input['bank_name'] ?? '');
                $personName = trim($input['person_name'] ?? '');
                $unpaidAmount = floatval($input['unpaid_amount'] ?? 0);
                $paidAmount = floatval($input['paid_amount'] ?? 0);
                $paidMethod = $input['paid_method'] ?? 'Cash';

                // Payment method specific validation
                if ($paymentMethod === 'Bank' && empty($bankName)) {
                    http_response_code(400);
                    echo json_encode(['success' => false, 'message' => 'Bank name is required for Bank payments']);
                    exit;
                }

                if ($paymentMethod === 'Credit') {
                    if (empty($personName)) {
                        http_response_code(400);
                        echo json_encode(['success' => false, 'message' => 'Person name is required for Credit transactions']);
                        exit;
                    }
                    if ($unpaidAmount <= 0) {
                        http_response_code(400);
                        echo json_encode(['success' => false, 'message' => 'Valid unpaid amount is required for Credit transactions']);
                        exit;
                    }
                    if ($paidMethod === 'Bank' && empty($bankName)) {
                        http_response_code(400);
                        echo json_encode(['success' => false, 'message' => 'Bank name is required for Bank payments in Credit transactions']);
                        exit;
                    }
                }

                // Get vehicle tariff
                $stmt = $pdo->prepare("SELECT tariff, partial_tariff FROM vehicles WHERE id = ? AND organization_id = ?");
                $stmt->execute([$vehicleId, $organizationId]);
                $vehicle = $stmt->fetch(PDO::FETCH_ASSOC);

                if (!$vehicle) {
                    http_response_code(404);
                    echo json_encode(['success' => false, 'message' => 'Vehicle not found']);
                    exit;
                }

                $tariff = ($washType === 'partial') ? floatval($vehicle['partial_tariff']) : floatval($vehicle['tariff']);
                $totalCommission = $tariff * 0.40;
                $commissionPerWorker = $totalCommission / count($workerIds);

                // Calculate cash and bank amounts based on payment method
                $cashAmount = 0;
                $bankAmount = 0;

                switch ($paymentMethod) {
                    case 'Cash':
                        $cashAmount = $tariff;
                        break;
                    case 'Bank':
                        $bankAmount = $tariff;
                        break;
                    case 'Credit':
                        if ($paidMethod === 'Cash') {
                            $cashAmount = $paidAmount;
                        } else {
                            $bankAmount = $paidAmount;
                        }
                        break;
                }

                $pdo->beginTransaction();

                try {
                    // Insert transaction
                    $stmt = $pdo->prepare("
                        INSERT INTO carwash_transactions 
                        (organization_id, user_id, worker_id, worker_ids, vehicle_id, plate_number, wash_type, tariff, commission_amount, 
                         transaction_date, payment_method, bank_name, person_name, unpaid_amount, cash_amount, bank_amount) 
                        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), ?, ?, ?, ?, ?, ?)
                    ");
                    
                    $stmt->execute([
                        $organizationId,
                        $loggedInUserId,
                        $workerIds[0], // Main worker
                        json_encode($workerIds), // All workers as JSON
                        $vehicleId,
                        $plateNumber,
                        $washType,
                        $tariff,
                        $totalCommission,
                        $paymentMethod,
                        $bankName,
                        $personName,
                        $unpaidAmount,
                        $cashAmount,
                        $bankAmount
                    ]);

                    // Update worker commissions
                    foreach ($workerIds as $workerId) {
                        $stmt = $pdo->prepare("
                            UPDATE workers 
                            SET unpaid_commission = unpaid_commission + ? 
                            WHERE id = ? AND organization_id = ?
                        ");
                        $stmt->execute([$commissionPerWorker, $workerId, $organizationId]);
                    }

                    $pdo->commit();
                    echo json_encode(['success' => true, 'message' => 'Carwash transaction created successfully']);

                } catch (Exception $e) {
                    $pdo->rollBack();
                    http_response_code(500);
                    echo json_encode(['success' => false, 'message' => 'Failed to create transaction: ' . $e->getMessage()]);
                }
                break;
    // 4) Pay out a worker’s unpaid commission
    case 'pay_commission':
        if (empty($input['worker_id'])) {
            http_response_code(400);
            echo json_encode(['success'=>false,'message'=>'Worker ID required.']);
            exit;
        }
        $w = intval($input['worker_id']);
        // fetch unpaid amount
        $stmt = $pdo->prepare("
          SELECT unpaid_commission 
            FROM workers 
           WHERE id = :wid AND organization_id = :org
        ");
        $stmt->execute([':wid'=>$w,':org'=>$organizationId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row || $row['unpaid_commission'] <= 0) {
            echo json_encode(['success'=>false,'message'=>'Nothing to pay.']);
            exit;
        }
        $amt = $row['unpaid_commission'];
        $pdo->beginTransaction();
        // zero unpaid, add to paid
        $upd = $pdo->prepare("
          UPDATE workers
             SET paid_commission   = paid_commission + :amt,
                 unpaid_commission = 0
           WHERE id = :wid AND organization_id = :org
        ");
        $upd->execute([':amt'=>$amt,':wid'=>$w,':org'=>$organizationId]);
        // record in paid_commissions
        $ins = $pdo->prepare("
          INSERT INTO paid_commissions
            (organization_id,worker_id,amount,paid_at)
          VALUES
            (:org,:wid,:amt,NOW())
        ");
        $ins->execute([':org'=>$organizationId,':wid'=>$w,':amt'=>$amt]);
        $pdo->commit();

        echo json_encode(['success'=>true,'message'=>'Commission paid.']);
        break;




case 'get_commission_summary':
    $filter = $_GET['filter'] ?? $input['filter'] ?? 'daily';
    // decide date window
    if ($filter === 'weekly') {
        $start = "DATE_SUB(CURDATE(), INTERVAL 6 DAY)";          // 7-day window
        $end   = "NOW()";
        $between = " BETWEEN $start AND $end";
    } elseif ($filter === 'monthly') {
        $start = "CONCAT(DATE_FORMAT(CURDATE(), '%Y-%m'), '-01 00:00:00')";
        $end   = "NOW()";
        $between = " BETWEEN $start AND $end";
    } else {
        // daily: use passed start/end
        $start = $input['start'] ?? $_GET['start'];
        $end   = $input['end']   ?? $_GET['end'];
        $between = " BETWEEN :start AND :end";
    }

    // summary of workers
    $w = $pdo->prepare("
      SELECT
        COALESCE(SUM(unpaid_commission),0) AS total_unpaid,
        COALESCE(SUM(paid_commission),0)   AS total_paid
      FROM workers
     WHERE organization_id = :org
    ");
    $w->execute([':org'=>$organizationId]);
    $resW = $w->fetch(PDO::FETCH_ASSOC);

    // tariff sum in carwash_transactions
    $t = $pdo->prepare("
      SELECT COALESCE(SUM(tariff),0) AS tariff_sum
        FROM carwash_transactions
       WHERE organization_id = :org_id
         AND transaction_date $between
    ");
    // bind parameters only for daily
    if ($filter === 'daily') {
      $t->execute([':org_id'=>$organizationId, ':start'=>$start, ':end'=>$end]);
    } else {
      $t->execute([':org_id'=>$organizationId]);
    }
    $resT = $t->fetch(PDO::FETCH_ASSOC);

    echo json_encode([
      'success'     => true,
      'total_unpaid'=> $resW['total_unpaid'],
      'total_paid'  => $resW['total_paid'],
      'tariff_sum'  => $resT['tariff_sum']
    ]);
    break;

case 'get_carwash_transactions':
    $filter = $_GET['filter'] ?? 'daily';
    // same date logic…
    if ($filter==='weekly') {
      $whereDate = "cw.transaction_date BETWEEN DATE_SUB(CURDATE(), INTERVAL 6 DAY) AND NOW()";
    } elseif ($filter==='monthly') {
      $whereDate = "cw.transaction_date BETWEEN CONCAT(DATE_FORMAT(CURDATE(), '%Y-%m'), '-01 00:00:00') AND NOW()";
    } else {
      $whereDate = "cw.transaction_date BETWEEN :start AND :end";
    }
    $sql = "
      SELECT cw.id, w.name AS worker_name, v.name AS vehicle_name,
             cw.tariff, cw.commission_amount, cw.transaction_date, cw.payment_method, cw.bank_name
        FROM carwash_transactions cw
        JOIN workers w ON cw.worker_id = w.id
        JOIN vehicles v ON cw.vehicle_id = v.id
       WHERE cw.organization_id = :org
         AND $whereDate
       ORDER BY cw.transaction_date DESC
    ";
    $q = $pdo->prepare($sql);
    if ($filter==='daily') {
      $q->execute([':org'=>$organizationId, ':start'=>$_GET['start'], ':end'=>$_GET['end']]);
    } else {
      $q->execute([':org'=>$organizationId]);
    }
    echo json_encode(['success'=>true,'transactions'=>$q->fetchAll(PDO::FETCH_ASSOC)]);
    break;

case 'get_paid_commissions':
    $filter = $_GET['filter'] ?? 'daily';
    if ($filter==='weekly') {
      $whereDate = "pc.paid_at BETWEEN DATE_SUB(CURDATE(), INTERVAL 6 DAY) AND NOW()";
    } elseif ($filter==='monthly') {
      $whereDate = "pc.paid_at BETWEEN CONCAT(DATE_FORMAT(CURDATE(), '%Y-%m'), '-01 00:00:00') AND NOW()";
    } else {
      $whereDate = "pc.paid_at BETWEEN :start AND :end";
    }
    $sql = "
      SELECT pc.id, w.name AS worker_name, pc.amount, pc.paid_at
        FROM paid_commissions pc
        JOIN workers w ON pc.worker_id = w.id
       WHERE pc.organization_id = :org
         AND $whereDate
       ORDER BY pc.paid_at DESC
    ";
    $q = $pdo->prepare($sql);
    if ($filter==='daily') {
      $q->execute([':org'=>$organizationId, ':start'=>$_GET['start'], ':end'=>$_GET['end']]);
    } else {
      $q->execute([':org'=>$organizationId]);
    }
    echo json_encode(['success'=>true,'commissions'=>$q->fetchAll(PDO::FETCH_ASSOC)]);
    break;

case 'get_carwash_spendings':
    $filter = $_GET['filter'] ?? 'daily';
    if ($filter==='weekly') {
      $whereDate = "cs.transaction_date BETWEEN DATE_SUB(CURDATE(), INTERVAL 6 DAY) AND NOW()";
    } elseif ($filter==='monthly') {
      $whereDate = "cs.transaction_date BETWEEN CONCAT(DATE_FORMAT(CURDATE(), '%Y-%m'), '-01 00:00:00') AND NOW()";
    } else {
      $whereDate = "cs.transaction_date BETWEEN :start AND :end";
    }
    $sql = "
      SELECT cs.id,
             w.name       AS worker_name,
             cs.amount,
             cs.category,
             cs.reason,
             cs.transaction_date
        FROM car_spendings cs
        JOIN workers w ON cs.user_id = w.id
       WHERE cs.organization_id = :org
         AND $whereDate
       ORDER BY cs.transaction_date DESC
    ";
    $q = $pdo->prepare($sql);
    if ($filter==='daily') {
      $q->execute([':org'=>$organizationId, ':start'=>$_GET['start'], ':end'=>$_GET['end']]);
    } else {
      $q->execute([':org'=>$organizationId]);
    }
    echo json_encode(['success'=>true,'spendings'=>$q->fetchAll(PDO::FETCH_ASSOC)]);
    break;

case 'get_unpaid_transactions':
    $stmt = $pdo->prepare("SELECT id, customer_name, unpaid_amount, transaction_date FROM transactions WHERE unpaid_amount > 0 AND organization_id = :org_id ORDER BY transaction_date DESC");
    $stmt->execute([':org_id' => $organizationId]);
    $transactions = $stmt->fetchAll(PDO::FETCH_ASSOC);

    foreach ($transactions as &$transaction) {
        $itemStmt = $pdo->prepare("SELECT ti.quantity, ti.unit_price, ti.product_id, p.name AS product_name FROM transaction_items ti JOIN products p ON ti.product_id = p.id WHERE ti.transaction_id = :transaction_id");
        $itemStmt->execute([':transaction_id' => $transaction['id']]);
        $transaction['items'] = $itemStmt->fetchAll(PDO::FETCH_ASSOC);
    }

    echo json_encode(['success' => true, 'transactions' => $transactions]);
    break;

case 'pay_unpaid_amount':
    $data = $input;
    
    // Accept both 'amount' and 'paid_amount' fields
    $amount = $data['amount'] ?? $data['paid_amount'] ?? null;
    
    if (empty($data['transaction_id']) || $amount === null) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Transaction ID and amount are required.']);
        break;
    }

    $paymentMethod = $data['payment_method'] ?? 'cash';
    $bankName = $data['bank_name'] ?? null;
    
    // Handle partial payments
    $cashAmount = $data['cash_amount'] ?? 0;
    $bankAmount = $data['bank_amount'] ?? 0;
    $isPartial = $paymentMethod === 'partial';
    
    $pdo->beginTransaction();
    try {
        // Update transaction
        $stmt = $pdo->prepare("
            UPDATE transactions 
            SET unpaid_amount = unpaid_amount - :amount 
            WHERE id = :id AND organization_id = :org_id
        ");
        $stmt->execute([
            ':amount' => $amount, 
            ':id' => $data['transaction_id'], 
            ':org_id' => $organizationId
        ]);
        
        if ($stmt->rowCount() === 0) {
            throw new Exception('Transaction not found or no update made');
        }
        
        // Record payment details
        $insertStmt = $pdo->prepare("
            INSERT INTO transaction_payments (
                organization_id,
                transaction_id,
                payment_amount,
                payment_method,
                bank_name,
                created_at
            )
            VALUES (
                :org_id,
                :transaction_id,
                :payment_amount,
                :payment_method,
                :bank_name,
                NOW()
            )
        ");
        $insertStmt->execute([
            ':org_id' => $organizationId,
            ':transaction_id' => $data['transaction_id'],
            ':payment_amount' => $amount,
            ':payment_method' => $paymentMethod,
            ':bank_name' => $bankName
        ]);
        
        $pdo->commit();
        
        echo json_encode([
            'success' => true, 
            'message' => 'Payment successful.',
            'new_unpaid' => $pdo->query("SELECT unpaid_amount FROM transactions WHERE id = " . $data['transaction_id'])->fetchColumn()
        ]);
    } catch (Exception $e) {
        $pdo->rollBack();
        http_response_code(500);
        echo json_encode([
            'success' => false, 
            'message' => 'Payment failed: ' . $e->getMessage()
        ]);
    }
    break;

    // … previous cases …

       case 'manageProduct':
        if ($user['role'] !== 'admin') {
            http_response_code(403);
            echo json_encode(['message' => 'Unauthorized']);
            exit;
        }
        // Decide insert vs. update
        if (isset($input['product_id']) && $input['product_id']) {
            // === UPDATE ===
            // (Copy your updateProduct logic here)
            $required = ['product_id','name','import_price','selling_price','quantity','status'];
            foreach ($required as $f) {
                if (!isset($input[$f])) {
                    http_response_code(400);
                    echo json_encode(['message'=>"$f is required"]);
                    exit;
                }
            }
            $pdo->beginTransaction();
            try {
                // Scoped product update
                $stmt = $pdo->prepare(
                  "UPDATE products SET
                     name=?, description=?, import_price=?, selling_price=?
                   WHERE id=? AND organization_id=?"
                );
                $stmt->execute([
                  $input['name'], $input['description'] ?? '',
                  $input['import_price'], $input['selling_price'],
                  $input['product_id'], $organizationId
                ]);
                $stmt = $pdo->prepare(
                  "UPDATE product_inventory
                     SET quantity=?, status=?, status_changed_at=NOW()
                   WHERE product_id=?"
                );
                $stmt->execute([
                  $input['quantity'], $input['status'], $input['product_id']
                ]);
                
                recordActivity($pdo, $loggedInUserId, 'product_update', "Updated product ID: {$input['product_id']}", $organizationId);
                $pdo->commit();
                echo json_encode(['message'=>'Product updated']);
            } catch (Exception $e) {
                $pdo->rollBack();
                http_response_code(500);
                echo json_encode(['message'=>'Update failed: '.$e->getMessage()]);
            }
        } else {
            // === INSERT ===
            $required = ['name','category','import_price','selling_price','quantity','status'];
            foreach ($required as $f) {
                if (empty($input[$f])) {
                    http_response_code(400);
                    echo json_encode(['message'=>"$f is required"]);
                    exit;
                }
            }
            $pdo->beginTransaction();
            try {
                $stmt = $pdo->prepare(
                  "INSERT INTO products
                   (name, description, category, import_price, selling_price, organization_id)
                   VALUES (:name, :description, :category, :import_price, :selling_price, :org)"
                );
                $stmt->execute([
                  ':name' => $input['name'],
                  ':description' => $input['description'] ?? '',
                  ':category' => $input['category'],
                  ':import_price' => $input['import_price'],
                  ':selling_price' => $input['selling_price'],
                  ':org' => $organizationId
                ]);
                $pid = $pdo->lastInsertId();
                $stmt = $pdo->prepare(
                  "INSERT INTO product_inventory
                   (product_id, quantity, status)
                   VALUES (:pid, :quantity, :status)"
                );
                $stmt->execute([
                  ':pid' => $pid,
                  ':quantity' => $input['quantity'],
                  ':status'   => $input['status']
                ]);
                $pdo->commit();
                http_response_code(201);
                echo json_encode(['message'=>'Product added','product_id'=>$pid]);
            } catch (Exception $e) {
                $pdo->rollBack();
                http_response_code(500);
                echo json_encode(['message'=>'Add failed: '.$e->getMessage()]);
            }
        }
        break;

    

    // … existing getProducts, getProductDetails …  

        case 'checkout':
            try {
                // Validate cart data
                if (empty($input['cart'])) {
                    throw new Exception("Cart data is required");
                }
                
                $cart = json_decode($input['cart'], true);
                $paymentMethod = $input['payment_method'] ?? 'cash';
                $bankName = $input['bank_name'] ?? '';
                $customerName = $input['customer_name'] ?? '';
                $unpaidAmount = floatval($input['unpaid_amount'] ?? 0);
                $comment = $input['comment'] ?? '';
                $transactionDate = $input['transaction_date'] ?? date('Y-m-d H:i:s');

                // Begin transaction
                $pdo->beginTransaction();

                // 1. Create transaction record
                $stmt = $pdo->prepare("INSERT INTO transactions 
                    (user_id, organization_id, payment_method, bank_name, comment, unpaid_amount, customer_name, transaction_date, cash_amount, bank_amount)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
                $cashAmount = isset($input['cash_amount']) && ($input['cash_amount'] !== '' && $input['cash_amount'] !== null) ? (float)$input['cash_amount'] : null;
                $bankAmount = isset($input['bank_amount']) && ($input['bank_amount'] !== '' && $input['bank_amount'] !== null) ? (float)$input['bank_amount'] : null;
                $stmt->execute([
                    $loggedInUserId, 
                    $organizationId,
                    $paymentMethod,
                    $bankName, 
                    $comment, 
 $unpaidAmount, 
                    $customerName,
                    $transactionDate,
                    $cashAmount,
                    $bankAmount
                ]);
                error_log("Inserted cash_amount: " . $cashAmount);
                error_log("Inserted bank_amount: " . $bankAmount);
                $transactionId = $pdo->lastInsertId();

                // 2. Process each cart item
                foreach ($cart as $item) {
                    if (empty($item['product_id']) || empty($item['quantity']) || empty($item['price'])) {
                        throw new Exception("Invalid cart item format");
                    }

                    // Insert transaction item
                    $stmt = $pdo->prepare("INSERT INTO transaction_items 
                        (transaction_id, product_id, quantity, unit_price)
                        VALUES (?, ?, ?, ?)");
                    $stmt->execute([
                        $transactionId,
                        $item['product_id'],
                        $item['quantity'],
                        $item['price']
                    ]);

                    // Update inventory
                    $stmt = $pdo->prepare("UPDATE product_inventory 
                        SET quantity = quantity - ? 
                        WHERE product_id = ? AND quantity >= ?");
                    $stmt->execute([$item['quantity'], $item['product_id'], $item['quantity']]);

                    if ($stmt->rowCount() === 0) {
                        throw new Exception("Insufficient inventory for product ID: " . $item['product_id']);
                    }
                }

                // Commit transaction
                $pdo->commit();

                echo json_encode([
                    'success' => true,
                    'message' => 'Checkout completed',
                    'transaction_id' => $transactionId,
                    'cash_amount' => $cashAmount,
                    'bank_amount' => $bankAmount,
                    'input_cash' => $input['cash_amount'] ?? 'not set',
                    'input_bank' => $input['bank_amount'] ?? 'not set'
                ]);
            } catch (Exception $e) {
                $pdo->rollBack();
                http_response_code(400);
                echo json_encode(['success' => false, 'message' => $e->getMessage()]);
            }
            break;







 case 'checkout2':
            try {
                // Validate cart data
                if (empty($input['cart'])) {
                    throw new Exception("Cart data is required");
                }
                
                $cart = json_decode($input['cart'], true);
                $paymentMethod = $input['payment_method'] ?? 'cash';
                $bankName = $input['bank_name'] ?? '';
                $customerName = $input['customer_name'] ?? '';
                $unpaidAmount = floatval($input['unpaid_amount'] ?? 0);
                $comment = $input['comment'] ?? '';

                // Begin transaction
                $pdo->beginTransaction();

                // 1. Create transaction record
                $stmt = $pdo->prepare("INSERT INTO new_transactions 
                    (user_id, organization_id, payment_method, bank_name, comment, unpaid_amount, customer_name, transaction_date, cash_amount, bank_amount)
                    VALUES (?, ?, ?, ?, ?, ?, ?, NOW(), ?, ?)");
                $cashAmount = isset($input['cash_amount']) && ($input['cash_amount'] !== '' && $input['cash_amount'] !== null) ? (float)$input['cash_amount'] : null;
                $bankAmount = isset($input['bank_amount']) && ($input['bank_amount'] !== '' && $input['bank_amount'] !== null) ? (float)$input['bank_amount'] : null;
                $stmt->execute([
                    $loggedInUserId, 
                    $organizationId,
                    $paymentMethod,
                    $bankName, 
                    $comment, 
                    $unpaidAmount, 
                    $customerName,
                    $cashAmount,
                    $bankAmount
                ]);
                error_log("Inserted cash_amount: " . $cashAmount);
                error_log("Inserted bank_amount: " . $bankAmount);
                $transactionId = $pdo->lastInsertId();

                // 2. Process each cart item
                foreach ($cart as $item) {
                    if (empty($item['product_id']) || empty($item['quantity']) || empty($item['price'])) {
                        throw new Exception("Invalid cart item format");
                    }

                    // Insert transaction item
                    $stmt = $pdo->prepare("INSERT INTO new_transaction_items 
                        (transaction_id, product_id, quantity, unit_price)
                        VALUES (?, ?, ?, ?)");
                    $stmt->execute([
                        $transactionId,
                        $item['product_id'],
                        $item['quantity'],
                        $item['price']
                    ]);

                    // Update inventory
                   
                }

                // Commit transaction
                $pdo->commit();

                echo json_encode([
                    'success' => true,
                    'message' => 'Checkout completed',
                    'transaction_id' => $transactionId,
                    'cash_amount' => $cashAmount,
                    'bank_amount' => $bankAmount,
                    'input_cash' => $input['cash_amount'] ?? 'not set',
                    'input_bank' => $input['bank_amount'] ?? 'not set'
                ]);
            } catch (Exception $e) {
                $pdo->rollBack();
                http_response_code(400);
                echo json_encode(['success' => false, 'message' => $e->getMessage()]);
            }
            break;








case 'orderProduct':
    // Validate input
    $requiredFields = ['product_id', 'quantity', 'ordered_price', 'selling_price', 'payment_method'];
    foreach ($requiredFields as $field) {
        if (!isset($input[$field])) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => "$field is required"]);
            exit;
        }
    }

    $productId = $input['product_id'];
    $quantity = (int)$input['quantity'];
    $orderedPrice = (float)$input['ordered_price'];
    $sellingPrice = (float)$input['selling_price'];
    $paymentMethod = $input['payment_method'];
    $bankName = $input['bank_name'] ?? null;
    $paidAmount = (float)($input['paid_amount'] ?? 0);

    // Get product details
    $stmt = $pdo->prepare("SELECT name FROM products WHERE id = :id AND organization_id = :org_id");
    $stmt->execute([':id' => $productId, ':org_id' => $organizationId]);
    $product = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$product) {
        http_response_code(404);
        echo json_encode(['success' => false, 'message' => 'Product not found']);
        exit;
    }

    // Calculate amounts
    $totalAmount = $orderedPrice * $quantity;
    $unpaidAmount = $totalAmount - $paidAmount;

    // Validate payment
    if ($paymentMethod === 'credit' && $paidAmount > 0) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Credit orders must have paid_amount = 0']);
        exit;
    }

    // Insert order
    $stmt = $pdo->prepare("INSERT INTO product_orders (
        user_id, organization_id, product_id, product_name, quantity,
        ordered_price, selling_price, payment_method, bank_name,
        paid_amount, unpaid_amount
    ) VALUES (
        :user_id, :org_id, :product_id, :product_name, :quantity,
        :ordered_price, :selling_price, :payment_method, :bank_name,
        :paid_amount, :unpaid_amount
    )");

    $stmt->execute([
        ':user_id' => $loggedInUserId,
        ':org_id' => $organizationId,
        ':product_id' => $productId,
        ':product_name' => $product['name'],
        ':quantity' => $quantity,
        ':ordered_price' => $orderedPrice,
        ':selling_price' => $sellingPrice,
        ':payment_method' => $paymentMethod,
        ':bank_name' => $bankName,
        ':paid_amount' => $paidAmount,
        ':unpaid_amount' => $unpaidAmount
    ]);

    $orderId = $pdo->lastInsertId();
    recordActivity($pdo, $loggedInUserId, 'order_created', "Ordered $quantity of {$product['name']}", $organizationId);

    echo json_encode(['success' => true, 'message' => 'Order created', 'order_id' => $orderId]);
    break;

case 'receiveOrder':
    if (empty($input['order_id'])) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'order_id is required']);
        exit;
    }

    // Get order details
    $stmt = $pdo->prepare("SELECT * FROM product_orders 
        WHERE id = :id AND organization_id = :org_id AND status = 'ordered'");
    $stmt->execute([':id' => $input['order_id'], ':org_id' => $organizationId]);
    $order = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$order) {
        http_response_code(404);
        echo json_encode(['success' => false, 'message' => 'Order not found or already received']);
        exit;
    }

    // Update product prices and inventory
    $pdo->beginTransaction();
    try {
        // Update product prices
        $stmt = $pdo->prepare("UPDATE products 
            SET import_price = :import_price, selling_price = :selling_price 
            WHERE id = :product_id");
        $stmt->execute([
            ':import_price' => $order['ordered_price'],
            ':selling_price' => $order['selling_price'],
            ':product_id' => $order['product_id']
        ]);

        // Update inventory
        $stmt = $pdo->prepare("SELECT id FROM product_inventory 
            WHERE product_id = :product_id");
        $stmt->execute([':product_id' => $order['product_id']]);
        $inventory = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($inventory) {
            // Update existing inventory
            $stmt = $pdo->prepare("UPDATE product_inventory 
                SET quantity = quantity + :quantity 
                WHERE id = :id");
            $stmt->execute([
                ':quantity' => $order['quantity'],
                ':id' => $inventory['id']
            ]);
        } else {
            // Create new inventory record
            $stmt = $pdo->prepare("INSERT INTO product_inventory 
                (product_id, quantity, status) 
                VALUES (:product_id, :quantity, 'in_store')");
            $stmt->execute([
                ':product_id' => $order['product_id'],
                ':quantity' => $order['quantity']
            ]);
        }

        // Update order status
        $stmt = $pdo->prepare("UPDATE product_orders 
            SET status = 'received', received_at = NOW() 
            WHERE id = :id");
        $stmt->execute([':id' => $order['id']]);

        $pdo->commit();
        recordActivity($pdo, $loggedInUserId, 'order_received', 
            "Received {$order['quantity']} of {$order['product_name']}", $organizationId);
        
        echo json_encode(['success' => true, 'message' => 'Order received']);
    } catch (Exception $e) {
        $pdo->rollBack();
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => 'Failed to receive order: ' . $e->getMessage()]);
    }
    break;

case 'payOrderCredit':
    if (empty($input['order_id']) || empty($input['amount']) || empty($input['payment_method'])) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Missing required fields']);
        exit;
    }

    $amount = (float)$input['amount'];
    $paymentMethod = $input['payment_method'];
    $bankName = $input['bank_name'] ?? null;

    // Get order details
    $stmt = $pdo->prepare("SELECT * FROM product_orders 
        WHERE id = :id AND organization_id = :org_id 
        AND status = 'received' AND unpaid_amount > 0");
    $stmt->execute([':id' => $input['order_id'], ':org_id' => $organizationId]);
    $order = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$order) {
        http_response_code(404);
        echo json_encode(['success' => false, 'message' => 'Order not found or no unpaid amount']);
        exit;
    }

    if ($amount > $order['unpaid_amount']) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Amount exceeds unpaid balance']);
        exit;
    }

    $pdo->beginTransaction();
    try {
        // Update order balances
        $stmt = $pdo->prepare("UPDATE product_orders 
            SET paid_amount = paid_amount + :amount, 
                unpaid_amount = unpaid_amount - :amount 
            WHERE id = :id");
        $stmt->execute([
            ':amount' => $amount,
            ':id'     => $order['id']
        ]);

        // Record spending with zero amount, but note real amount in reason
        $stmt = $pdo->prepare("INSERT INTO spendings 
            (user_id, organization_id, amount, category, reason, payment_method, bank_name)
            VALUES (:user_id, :org_id, :amount, 'purchase', :reason, :payment_method, :bank_name)");
        
        $reason = sprintf(
            "Credit payment of %.2f ETB for order #%d (%s)",
            $amount,
            $order['id'],
            $order['product_name']
        );
        $stmt->execute([
            ':user_id'        => $loggedInUserId,
            ':org_id'         => $organizationId,
            ':amount'         => 0,               // always record zero here
            ':reason'         => $reason,
            ':payment_method' => $paymentMethod,
            ':bank_name'      => $bankName
        ]);

        $pdo->commit();
        recordActivity(
            $pdo,
            $loggedInUserId,
            'credit_payment',
            sprintf("Paid %.2f for order #%d", $amount, $order['id']),
            $organizationId
        );

        echo json_encode(['success' => true, 'message' => 'Payment recorded']);
    } catch (Exception $e) {
        $pdo->rollBack();
        http_response_code(500);
        echo json_encode([
            'success' => false,
            'message' => 'Payment failed: ' . $e->getMessage()
        ]);
    }
    break;
    
case 'getProductOrders':
    $status = $_GET['status'] ?? 'all';
    $sql = "SELECT * FROM product_orders WHERE organization_id = :org_id";
    
    $params = [':org_id' => $organizationId];
    if ($status !== 'all') {
        $sql .= " AND status = :status";
        $params[':status'] = $status;
    }
    
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $orders = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    echo json_encode(['success' => true, 'orders' => $orders]);

case 'delete_sale':
            if (empty($input['sale_id'])) {
                http_response_code(400);
                echo json_encode(['success' => false, 'message' => 'Sale ID is required.']);
                break;
            }

            $saleId = $input['sale_id'];

            try {
                $pdo->beginTransaction();

                // Get sale item details
                $stmt = $pdo->prepare("SELECT ti.product_id, ti.quantity, ti.transaction_id 
                                       FROM transaction_items ti 
                                       WHERE ti.id = :saleId");
                $stmt->bindParam(':saleId', $saleId, PDO::PARAM_INT);
                $stmt->execute();
                $saleItem = $stmt->fetch(PDO::FETCH_ASSOC);

                if (!$saleItem) {
                    http_response_code(404);
                    echo json_encode(['success' => false, 'message' => 'Sale not found.']);
                    $pdo->rollBack();
                    break;
                }

                $productId = $saleItem['product_id'];
                $quantity = $saleItem['quantity'];
                $transactionId = $saleItem['transaction_id'];

                // Restore product quantity
                $updateStmt = $pdo->prepare("UPDATE product_inventory SET quantity = quantity + :quantity WHERE product_id = :productId");
                $updateStmt->bindParam(':quantity', $quantity, PDO::PARAM_INT);
                $updateStmt->bindParam(':productId', $productId, PDO::PARAM_INT);
                $updateStmt->execute();

                // Delete the transaction item
                $stmt = $pdo->prepare("DELETE FROM transaction_items WHERE id = :saleId");
                $stmt->bindParam(':saleId', $saleId, PDO::PARAM_INT);
                $stmt->execute();

                // Check if transaction has any remaining items
                $stmt = $pdo->prepare("SELECT COUNT(*) AS item_count FROM transaction_items WHERE transaction_id = :transactionId");
                $stmt->bindParam(':transactionId', $transactionId, PDO::PARAM_INT);
                $stmt->execute();
                $result = $stmt->fetch(PDO::FETCH_ASSOC);

                if ($result['item_count'] == 0) {
                    // Delete the transaction if no items left
                    $stmt = $pdo->prepare("DELETE FROM transactions WHERE id = :transactionId");
                    $stmt->bindParam(':transactionId', $transactionId, PDO::PARAM_INT);
                    $stmt->execute();
                }

                $pdo->commit();
                echo json_encode(['success' => true, 'message' => 'Sale deleted successfully and product quantity restored']);

            } catch (PDOException $e) {
                $pdo->rollBack();
                http_response_code(500);
                error_log("Delete sale error: " . $e->getMessage());
                echo json_encode(['success' => false, 'message' => 'Failed to delete sale: ' . $e->getMessage()]);
            }
            break;
            




    case 'delete_sale2':
            if (empty($input['sale_id'])) {
                http_response_code(400);
                echo json_encode(['success' => false, 'message' => 'Sale ID is required.']);
                break;
            }

            $saleId = $input['sale_id'];

            try {
                $pdo->beginTransaction();

                // Get sale item details
                $stmt = $pdo->prepare("SELECT ti.product_id, ti.quantity, ti.transaction_id 
                                       FROM new_transaction_items ti 
                                       WHERE ti.id = :saleId");
                $stmt->bindParam(':saleId', $saleId, PDO::PARAM_INT);
                $stmt->execute();
                $saleItem = $stmt->fetch(PDO::FETCH_ASSOC);

                if (!$saleItem) {
                    http_response_code(404);
                    echo json_encode(['success' => false, 'message' => 'Sale not found.']);
                    $pdo->rollBack();
                    break;
                }

                $productId = $saleItem['product_id'];
                $quantity = $saleItem['quantity'];
                $transactionId = $saleItem['transaction_id'];

                // For new transactions we do not adjust product inventory here,
                // because inventory was not decremented during creation of new_transaction_items.

                // Delete the transaction item
                $stmt = $pdo->prepare("DELETE FROM new_transaction_items WHERE id = :saleId");
                $stmt->bindParam(':saleId', $saleId, PDO::PARAM_INT);
                $stmt->execute();

                // Check if transaction has any remaining items
                $stmt = $pdo->prepare("SELECT COUNT(*) AS item_count FROM new_transaction_items WHERE transaction_id = :transactionId");
                $stmt->bindParam(':transactionId', $transactionId, PDO::PARAM_INT);
                $stmt->execute();
                $result = $stmt->fetch(PDO::FETCH_ASSOC);

                if ($result['item_count'] == 0) {
                    // Delete the transaction if no items left
                    $stmt = $pdo->prepare("DELETE FROM new_transactions WHERE id = :transactionId");
                    $stmt->bindParam(':transactionId', $transactionId, PDO::PARAM_INT);
                    $stmt->execute();
                }

                $pdo->commit();
                echo json_encode(['success' => true, 'message' => 'Sale deleted successfully and product quantity restored']);

            } catch (PDOException $e) {
                $pdo->rollBack();
                http_response_code(500);
                error_log("Delete sale error: " . $e->getMessage());
                echo json_encode(['success' => false, 'message' => 'Failed to delete sale: ' . $e->getMessage()]);
            }
            break;






        case 'add_bank_deposit':
            // 1. Validation
            $requiredFields = ['amount', 'bank_name', 'deposit_date'];
            foreach ($requiredFields as $field) {
                if (empty($input[$field])) {
                    http_response_code(400);
                    echo json_encode(['success' => false, 'message' => "Missing required field: $field"]);
                    exit;
                }
            }

            // Sanitize and prepare data
            $userId = $loggedInUserId; // Use authenticated user ID
            $orgId = $organizationId; // Use authenticated organization ID
            $amount = filter_var($input['amount'], FILTER_VALIDATE_FLOAT);
            $bankName = htmlspecialchars(strip_tags($input['bank_name']));
            $depositDate = htmlspecialchars(strip_tags($input['deposit_date']));
            $accountNumber = isset($input['account_number']) ? htmlspecialchars(strip_tags($input['account_number'])) : null;
            $referenceNumber = isset($input['reference_number']) ? htmlspecialchars(strip_tags($input['reference_number'])) : null;
            $comment = isset($input['comment']) ? htmlspecialchars(strip_tags($input['comment'])) : null;

            if ($amount === false || $amount <= 0) {
                http_response_code(400);
                echo json_encode(['success' => false, 'message' => 'Invalid amount provided.']);
                echo json_encode(['success' => false, 'message' => 'Organization ID is missing from token.']);
                exit;
            }
            $organization_id = $decoded->organization_id;

            try {
                // Fetches all workers for the organization for populating selectors in the UI.
                $sql = "SELECT id, name, unpaid_commission FROM workers WHERE organization_id = :organization_id ORDER BY name ASC";
                $stmt = $pdo->prepare($sql);
                $stmt->bindParam(':organization_id', $organization_id, PDO::PARAM_INT);
                $stmt->execute();
                $workers = $stmt->fetchAll(PDO::FETCH_ASSOC);

                http_response_code(200);
                echo json_encode(['success' => true, 'workers' => $workers]);
            } catch (PDOException $e) {
                http_response_code(500);
                // Send detailed error message for debugging
                echo json_encode(['success' => false, 'message' => 'API Error in get_unpaid_workers: ' . $e->getMessage()]);
            }
            break;

        // Removed duplicate case - using the one above at line 2051

        case 'get_vehicles':
            if (!isset($decoded->organization_id)) {
                http_response_code(400);
                echo json_encode(['success' => false, 'message' => 'Organization ID is missing from token.']);
                exit;
            }
            $organization_id = $decoded->organization_id;

            try {
                // Corrected to fetch all vehicles for the organization
                $sql = "SELECT id, name, tariff, partial_tariff FROM vehicles WHERE organization_id = :organization_id ORDER BY name ASC";
                $stmt = $pdo->prepare($sql);
                $stmt->bindParam(':organization_id', $organization_id, PDO::PARAM_INT);
                $stmt->execute();
                $vehicles = $stmt->fetchAll(PDO::FETCH_ASSOC);

                http_response_code(200);
                echo json_encode(['success' => true, 'vehicles' => $vehicles]);
            } catch (PDOException $e) {
                http_response_code(500);
                error_log("API Error in get_vehicles: " . $e->getMessage());
                // Send detailed error message for debugging
                echo json_encode(['success' => false, 'message' => 'API Error in get_vehicles: ' . $e->getMessage()]);
            }
            break;

        case 'get_daily_carwash_transactions':
            if (!isset($decoded->organization_id)) {
                http_response_code(400);
                echo json_encode(['success' => false, 'message' => 'Organization ID is missing from token.']);
                exit;
            }
            $organization_id = $decoded->organization_id;

            try {
                $sql = "SELECT 
                            ct.id,
                            ct.plate_number,
                            v.name AS vehicle_type,
                            ct.tariff AS amount,
                            ct.payment_method,
                            ct.bank_name,
                            ct.transaction_date,
                            CASE 
                                WHEN ct.wash_type IS NOT NULL THEN ct.wash_type
                                WHEN ct.tariff = v.partial_tariff THEN 'partial'
                                ELSE 'full'
                            END AS wash_type,
                            GROUP_CONCAT(w.name SEPARATOR ', ') AS worker_names
                        FROM 
                            carwash_transactions ct
                        JOIN 
                            vehicles v ON ct.vehicle_id = v.id
                        LEFT JOIN 
                            workers w ON FIND_IN_SET(w.id, REPLACE(REPLACE(REPLACE(ct.worker_ids, '[', ''), ']', ''), '\"', '')) AND w.organization_id = ct.organization_id
                        WHERE 
                            ct.organization_id = :organization_id AND DATE(ct.transaction_date) = CURDATE()
                        GROUP BY 
                            ct.id
                        ORDER BY 
                            ct.transaction_date DESC";

                $stmt = $pdo->prepare($sql);
                $stmt->bindParam(':organization_id', $organization_id, PDO::PARAM_INT);
                $stmt->execute();
                $transactions = $stmt->fetchAll(PDO::FETCH_ASSOC);

                http_response_code(200);
                echo json_encode(['success' => true, 'transactions' => $transactions]);
            } catch (PDOException $e) {
                http_response_code(500);
                error_log("API Error in get_daily_carwash_transactions: " . $e->getMessage());
                echo json_encode(['success' => false, 'message' => 'API Error in get_daily_carwash_transactions: ' . $e->getMessage()]);
            }
            break;

        case 'delete_carwash_transaction':
            // Only admins can delete carwash transactions
            if ($user['role'] !== 'admin') {
                http_response_code(403);
                echo json_encode(['success' => false, 'message' => 'Unauthorized: admin role required']);
                exit;
            }

            if (!isset($decoded->organization_id)) {
                http_response_code(400);
                echo json_encode(['success' => false, 'message' => 'Organization ID is missing from token.']);
                exit;
            }

            if (empty($input['transaction_id'])) {
                http_response_code(400);
                echo json_encode(['success' => false, 'message' => 'Transaction ID is required']);
                exit;
            }

            $organization_id = $decoded->organization_id;
            $transaction_id = intval($input['transaction_id']);

            try {
                $pdo->beginTransaction();

                // First, get the transaction details to calculate commission reversal
                $stmt = $pdo->prepare("
                    SELECT worker_ids, commission_amount, tariff
                    FROM carwash_transactions 
                    WHERE id = :transaction_id AND organization_id = :organization_id
                ");
                $stmt->bindParam(':transaction_id', $transaction_id, PDO::PARAM_INT);
                $stmt->bindParam(':organization_id', $organization_id, PDO::PARAM_INT);
                $stmt->execute();
                $transaction = $stmt->fetch(PDO::FETCH_ASSOC);

                if (!$transaction) {
                    $pdo->rollBack();
                    http_response_code(404);
                    echo json_encode(['success' => false, 'message' => 'Transaction not found']);
                    exit;
                }

                // Parse worker IDs and calculate commission per worker
                $workerIds = json_decode($transaction['worker_ids'], true);
                if (!is_array($workerIds) || empty($workerIds)) {
                    $pdo->rollBack();
                    http_response_code(400);
                    echo json_encode(['success' => false, 'message' => 'Invalid worker data in transaction']);
                    exit;
                }

                // Calculate commission per worker (35% of tariff divided equally)
                $totalCommission = floatval($transaction['tariff']) * 0.40;
                $commissionPerWorker = $totalCommission / count($workerIds);

                // Subtract commission from each worker
                foreach ($workerIds as $workerId) {
                    $stmt = $pdo->prepare("
                        UPDATE workers 
                        SET unpaid_commission = GREATEST(0, unpaid_commission - :commission)
                        WHERE id = :worker_id AND organization_id = :organization_id
                    ");
                    $stmt->bindParam(':commission', $commissionPerWorker);
                    $stmt->bindParam(':worker_id', $workerId, PDO::PARAM_INT);
                    $stmt->bindParam(':organization_id', $organization_id, PDO::PARAM_INT);
                    $stmt->execute();
                }

                // Delete the transaction
                $stmt = $pdo->prepare("
                    DELETE FROM carwash_transactions 
                    WHERE id = :transaction_id AND organization_id = :organization_id
                ");
                $stmt->bindParam(':transaction_id', $transaction_id, PDO::PARAM_INT);
                $stmt->bindParam(':organization_id', $organization_id, PDO::PARAM_INT);
                $stmt->execute();

                if ($stmt->rowCount() === 0) {
                    $pdo->rollBack();
                    http_response_code(404);
                    echo json_encode(['success' => false, 'message' => 'Transaction not found or already deleted']);
                    exit;
                }

                $pdo->commit();
                
                http_response_code(200);
                echo json_encode([
                    'success' => true, 
                    'message' => 'Transaction deleted successfully and worker commissions adjusted',
                    'workers_affected' => count($workerIds),
                    'commission_per_worker_subtracted' => $commissionPerWorker
                ]);

            } catch (PDOException $e) {
                $pdo->rollBack();
                http_response_code(500);
                error_log("API Error in delete_carwash_transaction: " . $e->getMessage());
                echo json_encode(['success' => false, 'message' => 'Database error occurred while deleting transaction']);
            }
            break;

case 'get_daily_sales':
            if (!isset($decoded->organization_id)) {
                http_response_code(400);
                echo json_encode(['success' => false, 'message' => 'Organization ID is missing from token.']);
                exit;
            }

            $organization_id = $decoded->organization_id;

            try {
                // Corrected SQL query based on schema review
                $sql = "SELECT 
                            ti.id AS transaction_item_id,
                            p.name AS product_name, 
                            ti.quantity, 
                            ti.unit_price AS price, 
                            (ti.quantity * ti.unit_price) AS total_amount, 
                            t.payment_method, 
                            t.bank_name,
                            t.transaction_date
                        FROM transactions t
                        JOIN transaction_items ti ON t.id = ti.transaction_id
                        JOIN products p ON ti.product_id = p.id
                        WHERE t.organization_id = :org_id AND DATE(t.transaction_date) = CURDATE()
                        ORDER BY t.transaction_date DESC";

                $stmt = $pdo->prepare($sql);
                $stmt->bindParam(':org_id', $organization_id, PDO::PARAM_INT);
                $stmt->execute();
                $sales = $stmt->fetchAll(PDO::FETCH_ASSOC);

                http_response_code(200);
                echo json_encode(['success' => true, 'sales' => $sales]);

            } catch (PDOException $e) {
                http_response_code(500);
                // Log the detailed error on the server for debugging
                error_log("API Error in get_daily_sales: " . $e->getMessage());
                // Send a generic error message to the client
                echo json_encode(['success' => false, 'message' => 'Server Error: Could not retrieve daily sales.']);
            }
            break;





case 'get_daily_sales2':
            if (!isset($decoded->organization_id)) {
                http_response_code(400);
                echo json_encode(['success' => false, 'message' => 'Organization ID is missing from token.']);
                exit;
            }

            $organization_id = $decoded->organization_id;


            try {
                // Corrected SQL query based on schema review
                $sql = "SELECT 
                            ti.id AS transaction_item_id,
                            p.name AS product_name, 
                            ti.quantity, 
                            ti.unit_price AS price, 
                            (ti.quantity * ti.unit_price) AS total_amount, 
                            t.payment_method, 
                            t.bank_name,
                            t.transaction_date
                        FROM new_transactions t
                        JOIN new_transaction_items ti ON t.id = ti.transaction_id
                        JOIN products p ON ti.product_id = p.id
                        WHERE t.organization_id = :org_id AND DATE(t.transaction_date) = CURDATE()
                        ORDER BY t.transaction_date DESC";

                $stmt = $pdo->prepare($sql);
                $stmt->bindParam(':org_id', $organization_id, PDO::PARAM_INT);
                $stmt->execute();
                $sales = $stmt->fetchAll(PDO::FETCH_ASSOC);

                http_response_code(200);
                echo json_encode(['success' => true, 'sales' => $sales]);

            } catch (PDOException $e) {
                http_response_code(500);
                // Log the detailed error on the server for debugging
                error_log("API Error in get_daily_sales: " . $e->getMessage());
                // Send a generic error message to the client
                echo json_encode(['success' => false, 'message' => 'Server Error: Could not retrieve daily sales.']);
            }
            break;




            case 'getNewTransactions':
                // Get the user ID and organization ID from the token
                $userId = $_SESSION['user_id'];
                $organizationId = $decoded->organization_id;

            
                try {
                    // Query to fetch transactions
                    $stmt = $pdo->prepare("SELECT * FROM new_transactions WHERE organization_id = :organization_id ORDER BY transaction_date DESC");
                    $stmt->execute([':organization_id' => $organizationId]);
                    $transactions = $stmt->fetchAll(PDO::FETCH_ASSOC);

                // For each transaction, fetch its items
                    foreach ($transactions as &$transaction) {
                        $itemStmt = $pdo->prepare("SELECT * FROM new_transaction_items WHERE transaction_id = :transaction_id");
                        $itemStmt->execute([':transaction_id' => $transaction['id']]);
                        $items = $itemStmt->fetchAll(PDO::FETCH_ASSOC);
                        $transaction['items'] = $items;
                    }

                    echo json_encode([
                        'success' => true,
                        'transactions' => $transactions,
                        'debug' => [
                            'organizationId' => $organizationId,
                            'userId' => $userId,
                            'transactionCount' => count($transactions)
                        ]
                    ]);
                } catch (PDOException $e) {
                    http_response_code(500);
                    echo json_encode(['success' => false, 'message' => 'Database error: ' . $e->getMessage()]);
                }
                break;
                
             case 'payTransaction':
    $input = json_decode(file_get_contents('php://input'), true);
    $transactionId  = $input['transaction_id'] ?? null;
    $attachedAmount = isset($input['paid_amount']) ? (float)$input['paid_amount'] : 0;
    $paymentMethod = $input['payment_method'] ?? 'cash';
    $bankName = ($paymentMethod === 'bank') ? ($input['bank_name'] ?? null) : null;

    if (!$transactionId) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Transaction ID is required.']);
        exit;
    }

    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare("
            SELECT * 
            FROM new_transactions 
            WHERE id = :id AND organization_id = :org_id
        ");
        $stmt->execute([':id' => $transactionId, ':org_id' => $organizationId]);
        $transaction = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$transaction) {
            throw new Exception("Transaction not found or access denied.");
        }

        $originalUnpaid = (float)$transaction['unpaid_amount'];
        $newUnpaid      = max(0, $originalUnpaid - $attachedAmount);
        $now            = date('Y-m-d H:i:s');

        $insertTransactionStmt = $pdo->prepare("
            INSERT INTO transactions (
                user_id,
                organization_id,
                payment_method,
                bank_name,
                comment,
                unpaid_amount,
                customer_name,
                transaction_date,
                cash_amount,
                bank_amount
            )
            VALUES (
                :user_id,
                :organization_id,
                :payment_method,
                :bank_name,
                :comment,
                :unpaid_amount,
                :customer_name,
                :transaction_date,
                :cash_amount,
                :bank_amount
            )
        ");
        $insertTransactionStmt->execute([
            ':user_id'          => $transaction['user_id'],
            ':organization_id'  => $transaction['organization_id'],
            ':payment_method'   => $transaction['payment_method'],
            ':bank_name'        => $transaction['bank_name'],
            ':comment'          => $transaction['comment'],
            ':unpaid_amount'    => $newUnpaid,
            ':customer_name'    => $transaction['customer_name'],
            ':transaction_date' => $now,
            ':cash_amount'      => $transaction['cash_amount'],
            ':bank_amount'      => $transaction['bank_amount']
        ]);
        $newTransactionId = $pdo->lastInsertId();

        $stmt = $pdo->prepare("SELECT * FROM new_transaction_items WHERE transaction_id = :transaction_id");
        $stmt->execute([':transaction_id' => $transactionId]);
        $items = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $insertItemStmt = $pdo->prepare("
            INSERT INTO transaction_items (transaction_id, product_id, quantity, unit_price)
            VALUES (:transaction_id, :product_id, :quantity, :unit_price)
        ");
        foreach ($items as $item) {
            $insertItemStmt->execute([
                ':transaction_id' => $newTransactionId,
                ':product_id'     => $item['product_id'],
                ':quantity'       => $item['quantity'],
                ':unit_price'     => $item['unit_price']
            ]);
        }

        $insertPaymentStmt = $pdo->prepare("
            INSERT INTO transaction_payments (
                organization_id,
                transaction_id,
                payment_amount,
                payment_method,
                bank_name
            )
            VALUES (
                :organization_id,
                :transaction_id,
                :payment_amount,
                :payment_method,
                :bank_name
            )
        ");
        $insertPaymentStmt->execute([
            ':organization_id' => $organizationId,
            ':transaction_id'  => $newTransactionId,
            ':payment_amount'  => $attachedAmount,
            ':payment_method'  => $paymentMethod,
            ':bank_name'       => $bankName
        ]);

        $stmt = $pdo->prepare("DELETE FROM new_transaction_items WHERE transaction_id = :transaction_id");
        $stmt->execute([':transaction_id' => $transactionId]);

        $stmt = $pdo->prepare("DELETE FROM new_transactions WHERE id = :id");
        $stmt->execute([':id' => $transactionId]);

        $pdo->commit();
        echo json_encode([
            'success'    => true,
            'message'    => 'Transaction paid and moved successfully.',
            'new_unpaid' => $newUnpaid
        ]);

    } catch (Exception $e) {
        $pdo->rollBack();
        http_response_code(500);
        echo json_encode([
            'success' => false,
            'message' => 'Failed to pay transaction: ' . $e->getMessage()
        ]);
    }
    break;

        case 'get_product_orders':
            try {
                $statusFilter = $_GET['status'] ?? 'all';

                $sql = "SELECT po.*, p.name as product_name 
                        FROM product_orders po
                        JOIN products p ON po.product_id = p.id
                        WHERE po.organization_id = :org_id";

                if ($statusFilter !== 'all') {
                    $sql .= " AND po.status = :status";
                }

                $sql .= " ORDER BY po.created_at DESC";

                $stmt = $pdo->prepare($sql);
                $params = [':org_id' => $organizationId];
                if ($statusFilter !== 'all') {
                    $params[':status'] = $statusFilter;
                }
                
                $stmt->execute($params);
                $orders = $stmt->fetchAll(PDO::FETCH_ASSOC);

                http_response_code(200);
                echo json_encode(['success' => true, 'orders' => $orders]);
            } catch (Exception $e) {
                http_response_code(500);
                echo json_encode(['success' => false, 'message' => 'Failed to fetch product orders: ' . $e->getMessage()]);
            }
            break;

        case 'deleteOrder':
            try {
                $orderId = $input['order_id'] ?? null;
                if (empty($orderId)) {
                    http_response_code(400);
                    echo json_encode(['success' => false, 'message' => 'Order ID is required.']);
                    exit;
                }

                $stmt = $pdo->prepare("DELETE FROM product_orders WHERE id = :id AND organization_id = :org_id AND status = 'ordered'");
                $stmt->execute([':id' => $orderId, ':org_id' => $organizationId]);

                if ($stmt->rowCount() > 0) {
                    http_response_code(200);
                    echo json_encode(['success' => true, 'message' => 'Order deleted successfully.']);
                } else {
                    http_response_code(404);
                    echo json_encode(['success' => false, 'message' => 'Order not found or cannot be deleted.']);
                }
            } catch (Exception $e) {
                http_response_code(500);
                echo json_encode(['success' => false, 'message' => 'Failed to delete order: ' . $e->getMessage()]);
            }
            break;

        case 'create_worker':
            try {
                $name = $input['name'] ?? null;
                if (empty($name)) {
                    http_response_code(400);
                    echo json_encode(['success' => false, 'message' => 'Worker name is required.']);
                    exit;
                }

                $stmt = $pdo->prepare("INSERT INTO workers (name, organization_id) VALUES (:name, :org_id)");
                $stmt->execute([':name' => $name, ':org_id' => $organizationId]);

                http_response_code(201);
                echo json_encode(['success' => true, 'message' => 'Worker created successfully.']);
            } catch (Exception $e) {
                http_response_code(500);
                echo json_encode(['success' => false, 'message' => 'Failed to create worker: ' . $e->getMessage()]);
            }
            break;

        case 'get_workers':
            try {
                $stmt = $pdo->prepare("SELECT id, name FROM workers WHERE organization_id = :org_id");
                $stmt->execute([':org_id' => $organizationId]);
                $workers = $stmt->fetchAll(PDO::FETCH_ASSOC);
                http_response_code(200);
                echo json_encode(['success' => true, 'workers' => $workers]);
            } catch (Exception $e) {
                http_response_code(500);
                echo json_encode(['success' => false, 'message' => 'Failed to fetch workers: ' . $e->getMessage()]);
            }
            break;

        case 'delete_worker':
            try {
                $workerId = $input['worker_id'] ?? null;
                if (!$workerId) {
                    http_response_code(400);
                    echo json_encode(['success' => false, 'message' => 'Worker ID is required.']);
                    exit;
                }

                $stmt = $pdo->prepare("DELETE FROM workers WHERE id = :id AND organization_id = :org_id");
                $stmt->execute([':id' => $workerId, ':org_id' => $organizationId]);

                if ($stmt->rowCount() > 0) {
                    http_response_code(200);
                    echo json_encode(['success' => true, 'message' => 'Worker deleted successfully.']);
                } else {
                    http_response_code(404);
                    echo json_encode(['success' => false, 'message' => 'Worker not found or you do not have permission to delete.']);
                }
            } catch (Exception $e) {
                http_response_code(500);
                echo json_encode(['success' => false, 'message' => 'Failed to delete worker: ' . $e->getMessage()]);
            }
            break;

        case 'get_workers_with_credit':
            try {
                $stmt = $pdo->prepare("SELECT id, name, credit FROM workers WHERE organization_id = :org_id ORDER BY name ASC");
                $stmt->execute([':org_id' => $organizationId]);
                $workers = $stmt->fetchAll(PDO::FETCH_ASSOC);
                http_response_code(200);
                echo json_encode(['success' => true, 'workers' => $workers]);
            } catch (Exception $e) {
                http_response_code(500);
                echo json_encode(['success' => false, 'message' => 'Failed to fetch workers: ' . $e->getMessage()]);
            }
            break;

        case 'add_worker_credit':
            try {
                $workerId = $input['worker_id'] ?? null;
                $amount = $input['amount'] ?? null;

                if (empty($workerId) || empty($amount) || !is_numeric($amount) || $amount <= 0) {
                    http_response_code(400);
                    echo json_encode(['success' => false, 'message' => 'Valid Worker ID and a positive amount are required.']);
                    exit;
                }

                $pdo->beginTransaction();

                // Add credit to worker's total
                $stmt1 = $pdo->prepare("UPDATE workers SET credit = credit + :amount WHERE id = :id AND organization_id = :org_id");
                $stmt1->execute([':amount' => $amount, ':id' => $workerId, ':org_id' => $organizationId]);

                if ($stmt1->rowCount() === 0) {
                    throw new Exception('Worker not found or not part of your organization.');
                }

                // Log the credit transaction
                $stmt2 = $pdo->prepare("INSERT INTO workers_credit (organization_id, worker_id, amount) VALUES (:org_id, :worker_id, :amount)");
                $stmt2->execute([':org_id' => $organizationId, ':worker_id' => $workerId, ':amount' => $amount]);
                
                $pdo->commit();

                recordActivity($pdo, $loggedInUserId, 'add_worker_credit', 'Added ' . $amount . ' credit for worker ID ' . $workerId, $organizationId);

                http_response_code(200);
                echo json_encode(['success' => true, 'message' => 'Credit added successfully.']);

            } catch (Exception $e) {
                $pdo->rollBack();
                http_response_code(500);
                echo json_encode(['success' => false, 'message' => 'Failed to add credit: ' . $e->getMessage()]);
            }
            break;

        case 'pay_worker_credit':
            try {
                $workerId = $input['worker_id'] ?? null;
                $amount = $input['amount'] ?? null;

                if (empty($workerId) || empty($amount) || !is_numeric($amount) || $amount <= 0) {
                    http_response_code(400);
                    echo json_encode(['success' => false, 'message' => 'Valid Worker ID and a positive amount are required.']);
                    exit;
                }

                $pdo->beginTransaction();

                // Check current credit
                $stmt = $pdo->prepare("SELECT credit FROM workers WHERE id = :worker_id AND organization_id = :org_id");
                $stmt->execute([':worker_id' => $workerId, ':org_id' => $organizationId]);
                $worker = $stmt->fetch(PDO::FETCH_ASSOC);

                if (!$worker) {
                    throw new Exception('Worker not found.');
                }

                if ($amount > $worker['credit']) {
                    throw new Exception('Payment amount cannot be greater than the outstanding credit.');
                }

                // Subtract from worker's credit
                $stmtUpdate = $pdo->prepare("UPDATE workers SET credit = credit - :amount WHERE id = :worker_id");
                $stmtUpdate->execute([':amount' => $amount, ':worker_id' => $workerId]);

                // Record the payment transaction
                $stmtInsert = $pdo->prepare("INSERT INTO paid_workers_credit (organization_id, worker_id, amount) VALUES (:org_id, :worker_id, :amount)");
                $stmtInsert->execute([':org_id' => $organizationId, ':worker_id' => $workerId, ':amount' => $amount]);

                $pdo->commit();

                recordActivity($pdo, $loggedInUserId, 'pay_worker_credit', 'Paid ' . $amount . ' credit for worker ID ' . $workerId, $organizationId);

                echo json_encode(['success' => true, 'message' => 'Credit paid successfully.']);
            } catch (Exception $e) {
                $pdo->rollBack();
                http_response_code(500);
                echo json_encode(['success' => false, 'message' => 'Failed to pay credit: ' . $e->getMessage()]);
            }
            break;

            case 'get_carwash_report':
                try {
                    // Accept from_date and to_date from GET or POST
                    $fromDate = $_GET['from_date'] ?? ($input['from_date'] ?? null);
                    $toDate = $_GET['to_date'] ?? ($input['to_date'] ?? null);
                    if (!$fromDate || !$toDate) {
                        http_response_code(400);
                        echo json_encode(['success' => false, 'message' => 'from_date and to_date are required']);
                        break;
                    }

                    // Prepare queries for each metric
                    // 1. Total Wash
                    $stmt = $pdo->prepare("SELECT COALESCE(SUM(tariff),0) as total_wash, COALESCE(SUM(commission_amount),0) as workers_percent FROM carwash_transactions WHERE organization_id = :org_id AND transaction_date BETWEEN :from AND :to");
                    $stmt->execute([
                        ':org_id' => $organizationId,
                        ':from' => $fromDate . ' 00:00:00',
                        ':to' => $toDate . ' 23:59:59'
                    ]);
                    $row = $stmt->fetch(PDO::FETCH_ASSOC);
                    $totalWash = (float)$row['total_wash'];
                    $workersPercent = (float)$row['workers_percent'];

                    // 2. Expense (car_spendings + workers_credit)
                    $stmt = $pdo->prepare("SELECT COALESCE(SUM(amount),0) as total FROM car_spendings WHERE organization_id = :org_id AND transaction_date BETWEEN :from AND :to");
                    $stmt->execute([
                        ':org_id' => $organizationId,
                        ':from' => $fromDate . ' 00:00:00',
                        ':to' => $toDate . ' 23:59:59'
                    ]);
                    $spendings = (float)$stmt->fetchColumn();

                    $stmt = $pdo->prepare("SELECT COALESCE(SUM(amount),0) as total FROM workers_credit WHERE organization_id = :org_id AND created_at BETWEEN :from AND :to");
                    $stmt->execute([
                        ':org_id' => $organizationId,
                        ':from' => $fromDate . ' 00:00:00',
                        ':to' => $toDate . ' 23:59:59'
                    ]);
                    $workersCredit = (float)$stmt->fetchColumn();

                    $expense = $spendings + $workersCredit;

                    // 3. Paid Workers Credit (for net income)
                    $stmt = $pdo->prepare("SELECT COALESCE(SUM(amount),0) as total FROM paid_workers_credit WHERE organization_id = :org_id AND created_at BETWEEN :from AND :to");
                    $stmt->execute([
                        ':org_id' => $organizationId,
                        ':from' => $fromDate . ' 00:00:00',
                        ':to' => $toDate . ' 23:59:59'
                    ]);
                    $paidWorkersCredit = (float)$stmt->fetchColumn();

                    // 4. Institutional Cost
                    $stmt = $pdo->prepare("SELECT COALESCE(SUM(amount),0) as total FROM car_spendings WHERE organization_id = :org_id AND category = 'institution' AND transaction_date BETWEEN :from AND :to");
                    $stmt->execute([
                        ':org_id' => $organizationId,
                        ':from' => $fromDate . ' 00:00:00',
                        ':to' => $toDate . ' 23:59:59'
                    ]);
                    $institutionalCost = (float)$stmt->fetchColumn();

                    // 5. Calculate total credit (unpaid amounts)
                    $stmt = $pdo->prepare("SELECT COALESCE(SUM(unpaid_amount),0) as total_credit FROM carwash_transactions WHERE organization_id = :org_id AND transaction_date BETWEEN :from AND :to AND unpaid_amount > 0");
                    $stmt->execute([
                        ':org_id' => $organizationId,
                        ':from' => $fromDate . ' 00:00:00',
                        ':to' => $toDate . ' 23:59:59'
                    ]);
                    $totalCredit = (float)$stmt->fetchColumn();

                    // 6. Net Income calculation
                    $netIncome = $totalWash - $workersPercent - $expense + $paidWorkersCredit;

                    // 7. Generate basic payment summary (keeping for compatibility)
                    $stmt = $pdo->prepare("
                        SELECT 
                            payment_method,
                            bank_name,
                            COUNT(*) as transaction_count,
                            SUM(tariff) as total_amount,
                            SUM(COALESCE(cash_amount, 0)) as total_cash,
                            SUM(COALESCE(bank_amount, 0)) as total_bank,
                            SUM(COALESCE(unpaid_amount, 0)) as total_unpaid
                        FROM carwash_transactions 
                        WHERE organization_id = :org_id 
                        AND transaction_date BETWEEN :from AND :to
                        GROUP BY payment_method, bank_name
                        ORDER BY payment_method, bank_name
                    ");
                    $stmt->execute([
                        ':org_id' => $organizationId,
                        ':from' => $fromDate . ' 00:00:00',
                        ':to' => $toDate . ' 23:59:59'
                    ]);
                    $paymentData = $stmt->fetchAll(PDO::FETCH_ASSOC);

                    // Get detailed transaction data for payment breakdown
                    $stmt = $pdo->prepare("
                        SELECT 
                            ct.payment_method,
                            ct.bank_name,
                            ct.person_name,
                            ct.tariff,
                            ct.transaction_date,
                            ct.unpaid_amount,
                            ct.cash_amount,
                            ct.bank_amount,
                            ct.vehicle_id
                        FROM carwash_transactions ct
                        WHERE ct.organization_id = :org_id 
                        AND ct.transaction_date BETWEEN :from AND :to
                        ORDER BY ct.transaction_date DESC
                    ");
                    $stmt->execute([
                        ':org_id' => $organizationId,
                        ':from' => $fromDate . ' 00:00:00',
                        ':to' => $toDate . ' 23:59:59'
                    ]);
                    $detailedTransactions = $stmt->fetchAll(PDO::FETCH_ASSOC);

                    // Process payment summary with individual transaction details
                    $paymentSummary = [];
                    
                    // Debug: Log the detailed transactions
                    error_log("Detailed transactions count: " . count($detailedTransactions));
                    
                    foreach ($detailedTransactions as $transaction) {
                        $method = $transaction['payment_method'];
                        $bankName = $transaction['bank_name'] ?? '';
                        $customerName = $transaction['person_name'] ?? '';
                        $tariff = (float)$transaction['tariff'];
                        $date = substr($transaction['transaction_date'], 0, 10); // YYYY-MM-DD
                        $vehicleId = $transaction['vehicle_id'] ?? 'Unknown';
                        $vehicle = 'Vehicle ID: ' . $vehicleId;
                        
                        // Initialize payment method if not exists
                        if (!isset($paymentSummary[$method])) {
                            $paymentSummary[$method] = [
                                'total' => 0,
                                'count' => 0,
                                'transactions' => []
                            ];
                            
                            if ($method === 'Bank') {
                                $paymentSummary[$method]['banks'] = [];
                            }
                            if ($method === 'Credit') {
                                $paymentSummary[$method]['customers'] = [];
                            }
                        }
                        
                        // Add transaction details based on payment method
                        if ($method === 'Cash') {
                            $paymentSummary[$method]['total'] += $tariff;
                            $paymentSummary[$method]['count']++;
                            $paymentSummary[$method]['transactions'][] = [
                                'date' => $date,
                                'vehicle' => $vehicle,
                                'amount' => $tariff
                            ];
                        } elseif ($method === 'Bank') {
                            $paymentSummary[$method]['total'] += $tariff;
                            $paymentSummary[$method]['count']++;
                            $paymentSummary[$method]['transactions'][] = [
                                'date' => $date,
                                'vehicle' => $vehicle,
                                'amount' => $tariff,
                                'bank' => $bankName
                            ];
                            
                            // Bank breakdown
                            if (!isset($paymentSummary[$method]['banks'][$bankName])) {
                                $paymentSummary[$method]['banks'][$bankName] = [
                                    'total' => 0,
                                    'count' => 0,
                                    'transactions' => []
                                ];
                            }
                            $paymentSummary[$method]['banks'][$bankName]['total'] += $tariff;
                            $paymentSummary[$method]['banks'][$bankName]['count']++;
                            $paymentSummary[$method]['banks'][$bankName]['transactions'][] = [
                                'date' => $date,
                                'vehicle' => $vehicle,
                                'amount' => $tariff
                            ];
                        } elseif ($method === 'Credit') {
                            $paymentSummary[$method]['total'] += $tariff;
                            $paymentSummary[$method]['count']++;
                            $paymentSummary[$method]['transactions'][] = [
                                'date' => $date,
                                'vehicle' => $vehicle,
                                'amount' => $tariff,
                                'customer' => $customerName
                            ];
                            
                            // Customer breakdown
                            if (!isset($paymentSummary[$method]['customers'][$customerName])) {
                                $paymentSummary[$method]['customers'][$customerName] = [
                                    'total' => 0,
                                    'count' => 0,
                                    'transactions' => []
                                ];
                            }
                            $paymentSummary[$method]['customers'][$customerName]['total'] += $tariff;
                            $paymentSummary[$method]['customers'][$customerName]['count']++;
                            $paymentSummary[$method]['customers'][$customerName]['transactions'][] = [
                                'date' => $date,
                                'vehicle' => $vehicle,
                                'amount' => $tariff
                            ];
                        }
                    }

                    // --- Fetch detailed transactions for each table ---
                    // carwash_transactions
                    $stmt = $pdo->prepare("SELECT * FROM carwash_transactions WHERE organization_id = :org_id AND transaction_date BETWEEN :from AND :to ORDER BY transaction_date DESC");
                    $stmt->execute([
                        ':org_id' => $organizationId,
                        ':from' => $fromDate . ' 00:00:00',
                        ':to' => $toDate . ' 23:59:59'
                    ]);
                    $carwashTransactions = $stmt->fetchAll(PDO::FETCH_ASSOC);

                    // car_spendings
                    $stmt = $pdo->prepare("SELECT * FROM car_spendings WHERE organization_id = :org_id AND transaction_date BETWEEN :from AND :to ORDER BY transaction_date DESC");
                    $stmt->execute([
                        ':org_id' => $organizationId,
                        ':from' => $fromDate . ' 00:00:00',
                        ':to' => $toDate . ' 23:59:59'
                    ]);
                    $carSpendings = $stmt->fetchAll(PDO::FETCH_ASSOC);

                    // workers_credit
                    $stmt = $pdo->prepare("SELECT * FROM workers_credit WHERE organization_id = :org_id AND created_at BETWEEN :from AND :to ORDER BY created_at DESC");
                    $stmt->execute([
                        ':org_id' => $organizationId,
                        ':from' => $fromDate . ' 00:00:00',
                        ':to' => $toDate . ' 23:59:59'
                    ]);
                    $workersCreditDetails = $stmt->fetchAll(PDO::FETCH_ASSOC);

                    // paid_workers_credit
                    $stmt = $pdo->prepare("SELECT * FROM paid_workers_credit WHERE organization_id = :org_id AND created_at BETWEEN :from AND :to ORDER BY created_at DESC");
                    $stmt->execute([
                        ':org_id' => $organizationId,
                        ':from' => $fromDate . ' 00:00:00',
                        ':to' => $toDate . ' 23:59:59'
                    ]);
                    $paidWorkersCreditDetails = $stmt->fetchAll(PDO::FETCH_ASSOC);

                    // paid_credit_transactions - Get all paid credit transactions for the period
                    $stmt = $pdo->prepare("
                        SELECT 
                            pct.*,
                            ct.vehicle_id,
                            ct.transaction_date as original_transaction_date,
                            u.username as recorded_by_username
                        FROM paid_credit_transactions pct
                        JOIN carwash_transactions ct ON pct.carwash_transaction_id = ct.id
                        LEFT JOIN users u ON pct.recorded_by_user_id = u.id
                        WHERE pct.organization_id = :org_id 
                        AND pct.payment_date BETWEEN :from AND :to
                        ORDER BY pct.payment_date DESC
                    ");
                    $stmt->execute([
                        ':org_id' => $organizationId,
                        ':from' => $fromDate . ' 00:00:00',
                        ':to' => $toDate . ' 23:59:59'
                    ]);
                    $paidCreditTransactions = $stmt->fetchAll(PDO::FETCH_ASSOC);

                    // Calculate total paid credits for the period
                    $totalPaidCredits = array_sum(array_column($paidCreditTransactions, 'paid_amount'));

                    // Adjust net income to include paid credits as income
                    $adjustedNetIncome = $netIncome + $totalPaidCredits;

                    http_response_code(200);
                    echo json_encode([
                        'success' => true,
                        'report' => [
                            'total_wash' => $totalWash,
                            'workers_percent' => $workersPercent,
                            'expense' => $expense-$institutionalCost,
                            'net_income' => $netIncome,
                            'institutional_cost' => $institutionalCost,
                            'total_credit' => $totalCredit,
                            'total_paid_credits' => $totalPaidCredits,
                            'adjusted_net_income' => $adjustedNetIncome
                        ],
                        'details' => [
                            'carwash_transactions' => $carwashTransactions,
                            'car_spendings' => $carSpendings,
                            'workers_credit' => $workersCreditDetails,
                            'paid_workers_credit' => $paidWorkersCreditDetails,
                            'paid_credit_transactions' => $paidCreditTransactions,
                            'payment_summary' => $paymentSummary
                        ]
                    ]);
                } catch (Exception $e) {
                    http_response_code(500);
                    echo json_encode(['success' => false, 'message' => 'Failed to fetch carwash report: ' . $e->getMessage()]);
                }
                break;

        case 'create_paid_credit_table':
            try {
                // Verify JWT token
                $token = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
                if (strpos($token, 'Bearer ') === 0) {
                    $token = substr($token, 7);
                }
                
                $decoded = JWT::decode($token, new Key($secretKey, $algorithm));
                
                // Create the paid_credit_transactions table
                $createTableSQL = "
                    CREATE TABLE IF NOT EXISTS `paid_credit_transactions` (
                      `id` int(11) NOT NULL AUTO_INCREMENT,
                      `organization_id` int(11) NOT NULL,
                      `carwash_transaction_id` int(11) NOT NULL,
                      `customer_name` varchar(255) NOT NULL,
                      `original_unpaid_amount` decimal(10,2) NOT NULL,
                      `paid_amount` decimal(10,2) NOT NULL,
                      `remaining_unpaid_amount` decimal(10,2) NOT NULL DEFAULT 0.00,
                      `payment_method` enum('Cash','Bank') NOT NULL DEFAULT 'Cash',
                      `bank_name` varchar(50) DEFAULT NULL,
                      `payment_date` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
                      `recorded_by_user_id` int(11) NOT NULL,
                      `notes` text DEFAULT NULL,
                      PRIMARY KEY (`id`),
                      KEY `idx_organization` (`organization_id`),
                      KEY `idx_carwash_transaction` (`carwash_transaction_id`),
                      KEY `idx_payment_date` (`payment_date`),
                      KEY `idx_customer_name` (`customer_name`)
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
                ";
                
                $pdo->exec($createTableSQL);
                
                echo json_encode([
                    'success' => true,
                    'message' => 'Table created successfully'
                ]);
            } catch (Exception $e) {
                http_response_code(500);
                echo json_encode([
                    'success' => false,
                    'message' => 'Error creating table: ' . $e->getMessage()
                ]);
            }
            break;

        case 'get_unpaid_credits':
            try {
                // Verify JWT token and get organization ID
                $token = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
                if (strpos($token, 'Bearer ') === 0) {
                    $token = substr($token, 7);
                }
                
                $decoded = JWT::decode($token, new Key($secretKey, $algorithm));
                $organizationId = $decoded->organization_id;
                
                // Check if paid_credit_transactions table exists
                $tableExists = false;
                try {
                    $stmt = $pdo->query("SELECT 1 FROM paid_credit_transactions LIMIT 1");
                    $tableExists = true;
                } catch (Exception $e) {
                    // Table doesn't exist, continue without JOIN
                }
                
                if ($tableExists) {
                    // Get all carwash transactions with unpaid amounts (with paid amounts calculation)
                    $stmt = $pdo->prepare("
                        SELECT 
                            ct.id,
                            ct.vehicle_id,
                            ct.person_name as customer_name,
                            ct.tariff,
                            ct.unpaid_amount,
                            ct.transaction_date,
                            ct.payment_method,
                            ct.bank_name,
                            COALESCE(SUM(pct.paid_amount), 0) as total_paid,
                            (ct.unpaid_amount - COALESCE(SUM(pct.paid_amount), 0)) as remaining_unpaid
                        FROM carwash_transactions ct
                        LEFT JOIN paid_credit_transactions pct ON ct.id = pct.carwash_transaction_id
                        WHERE ct.organization_id = :org_id 
                        AND ct.unpaid_amount > 0
                        GROUP BY ct.id
                        HAVING remaining_unpaid > 0
                        ORDER BY ct.transaction_date DESC
                    ");
                } else {
                    // Get all carwash transactions with unpaid amounts (without paid amounts calculation)
                    $stmt = $pdo->prepare("
                        SELECT 
                            ct.id,
                            ct.vehicle_id,
                            ct.person_name as customer_name,
                            ct.tariff,
                            ct.unpaid_amount,
                            ct.transaction_date,
                            ct.payment_method,
                            ct.bank_name,
                            0 as total_paid,
                            ct.unpaid_amount as remaining_unpaid
                        FROM carwash_transactions ct
                        WHERE ct.organization_id = :org_id 
                        AND ct.unpaid_amount > 0
                        ORDER BY ct.transaction_date DESC
                    ");
                }
                
                $stmt->bindParam(':org_id', $organizationId, PDO::PARAM_INT);
                $stmt->execute();
                
                $unpaidCredits = $stmt->fetchAll(PDO::FETCH_ASSOC);
                
                echo json_encode([
                    'success' => true,
                    'unpaid_credits' => $unpaidCredits,
                    'table_exists' => $tableExists
                ]);
            } catch (Exception $e) {
                http_response_code(500);
                echo json_encode([
                    'success' => false,
                    'message' => 'Error fetching unpaid credits: ' . $e->getMessage()
                ]);
            }
            break;

        case 'record_credit_payment':
            try {
                // Verify JWT token and get organization ID and user ID
                $token = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
                if (strpos($token, 'Bearer ') === 0) {
                    $token = substr($token, 7);
                }
                
                $decoded = JWT::decode($token, new Key($secretKey, $algorithm));
                $organizationId = $decoded->organization_id;
                $userId = $decoded->user_id ?? $decoded->id ?? 1; // Fallback to id or default to 1
                
                // Check if paid_credit_transactions table exists
                $tableExists = false;
                try {
                    $stmt = $pdo->query("SELECT 1 FROM paid_credit_transactions LIMIT 1");
                    $tableExists = true;
                } catch (Exception $e) {
                    // Table doesn't exist, create it first
                    $createTableSQL = "
                        CREATE TABLE IF NOT EXISTS `paid_credit_transactions` (
                          `id` int(11) NOT NULL AUTO_INCREMENT,
                          `organization_id` int(11) NOT NULL,
                          `carwash_transaction_id` int(11) NOT NULL,
                          `customer_name` varchar(255) NOT NULL,
                          `original_unpaid_amount` decimal(10,2) NOT NULL,
                          `paid_amount` decimal(10,2) NOT NULL,
                          `remaining_unpaid_amount` decimal(10,2) NOT NULL DEFAULT 0.00,
                          `payment_method` enum('Cash','Bank') NOT NULL DEFAULT 'Cash',
                          `bank_name` varchar(50) DEFAULT NULL,
                          `payment_date` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
                          `recorded_by_user_id` int(11) NOT NULL,
                          `notes` text DEFAULT NULL,
                          PRIMARY KEY (`id`),
                          KEY `idx_organization` (`organization_id`),
                          KEY `idx_carwash_transaction` (`carwash_transaction_id`),
                          KEY `idx_payment_date` (`payment_date`),
                          KEY `idx_customer_name` (`customer_name`)
                        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
                    ";
                    $pdo->exec($createTableSQL);
                    $tableExists = true;
                }
                
                // Validate required fields
                $carwashTransactionId = $input['carwash_transaction_id'] ?? null;
                $paidAmount = $input['paid_amount'] ?? null;
                $paymentMethod = $input['payment_method'] ?? 'Cash';
                $bankName = $input['bank_name'] ?? null;
                $notes = $input['notes'] ?? null;
                
                if (!$carwashTransactionId || !$paidAmount || $paidAmount <= 0) {
                    http_response_code(400);
                    echo json_encode([
                        'success' => false,
                        'message' => 'Carwash transaction ID and valid paid amount are required.'
                    ]);
                    break;
                }
                
                // Get the original carwash transaction
                $stmt = $pdo->prepare("
                    SELECT id, person_name, unpaid_amount 
                    FROM carwash_transactions 
                    WHERE id = :id AND organization_id = :org_id
                ");
                $stmt->bindParam(':id', $carwashTransactionId, PDO::PARAM_INT);
                $stmt->bindParam(':org_id', $organizationId, PDO::PARAM_INT);
                $stmt->execute();
                
                $carwashTransaction = $stmt->fetch(PDO::FETCH_ASSOC);
                if (!$carwashTransaction) {
                    http_response_code(404);
                    echo json_encode([
                        'success' => false,
                        'message' => 'Carwash transaction not found.'
                    ]);
                    break;
                }
                
                // Calculate total already paid
                $totalPaid = 0;
                if ($tableExists) {
                    $stmt = $pdo->prepare("
                        SELECT COALESCE(SUM(paid_amount), 0) as total_paid 
                        FROM paid_credit_transactions 
                        WHERE carwash_transaction_id = :id
                    ");
                    $stmt->bindParam(':id', $carwashTransactionId, PDO::PARAM_INT);
                    $stmt->execute();
                    $totalPaid = $stmt->fetchColumn();
                }
                
                $remainingUnpaid = $carwashTransaction['unpaid_amount'] - $totalPaid;
                
                // Validate payment amount doesn't exceed remaining unpaid
                if ($paidAmount > $remainingUnpaid) {
                    http_response_code(400);
                    echo json_encode([
                        'success' => false,
                        'message' => 'Payment amount exceeds remaining unpaid amount of ' . $remainingUnpaid . ' ETB.'
                    ]);
                    break;
                }
                
                // Record the payment
                $newRemainingUnpaid = $remainingUnpaid - $paidAmount;
                
                $stmt = $pdo->prepare("
                    INSERT INTO paid_credit_transactions 
                    (organization_id, carwash_transaction_id, customer_name, original_unpaid_amount, 
                     paid_amount, remaining_unpaid_amount, payment_method, bank_name, recorded_by_user_id, notes)
                    VALUES (:org_id, :carwash_id, :customer_name, :original_unpaid, :paid_amount, 
                            :remaining_unpaid, :payment_method, :bank_name, :user_id, :notes)
                ");
                
                $stmt->bindParam(':org_id', $organizationId, PDO::PARAM_INT);
                $stmt->bindParam(':carwash_id', $carwashTransactionId, PDO::PARAM_INT);
                $stmt->bindParam(':customer_name', $carwashTransaction['person_name'], PDO::PARAM_STR);
                $stmt->bindParam(':original_unpaid', $carwashTransaction['unpaid_amount'], PDO::PARAM_STR);
                $stmt->bindParam(':paid_amount', $paidAmount, PDO::PARAM_STR);
                $stmt->bindParam(':remaining_unpaid', $newRemainingUnpaid, PDO::PARAM_STR);
                $stmt->bindParam(':payment_method', $paymentMethod, PDO::PARAM_STR);
                $stmt->bindParam(':bank_name', $bankName, PDO::PARAM_STR);
                $stmt->bindParam(':user_id', $userId, PDO::PARAM_INT);
                $stmt->bindParam(':notes', $notes, PDO::PARAM_STR);
                
                $stmt->execute();
                
                echo json_encode([
                    'success' => true,
                    'message' => 'Payment recorded successfully.',
                    'remaining_unpaid' => $newRemainingUnpaid,
                    'table_created' => !$tableExists
                ]);
                
            } catch (Exception $e) {
                // Enhanced error logging
                error_log("Payment recording error: " . $e->getMessage());
                error_log("Stack trace: " . $e->getTraceAsString());
                error_log("Input data: " . json_encode($input));
                error_log("Decoded JWT: " . json_encode($decoded ?? 'Failed to decode'));
                error_log("User ID extracted: " . ($userId ?? 'NULL'));
                
                http_response_code(500);
                echo json_encode([
                    'success' => false,
                    'message' => 'Error recording payment: ' . $e->getMessage(),
                    'debug_info' => [
                        'error' => $e->getMessage(),
                        'line' => $e->getLine(),
                        'file' => basename($e->getFile())
                    ]
                ]);
            }
            break;

        case 'get_paid_credit_history':
            try {
                // Verify JWT token and get organization ID
                $token = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
                if (strpos($token, 'Bearer ') === 0) {
                    $token = substr($token, 7);
                }
                
                $decoded = JWT::decode($token, new Key($secretKey, $algorithm));
                $organizationId = $decoded->organization_id;
                
                // Get payment history for a specific carwash transaction or all
                $carwashTransactionId = $_GET['carwash_transaction_id'] ?? $input['carwash_transaction_id'] ?? null;
                
                $sql = "
                    SELECT 
                        pct.*,
                        ct.vehicle_id,
                        ct.transaction_date as original_transaction_date,
                        u.username as recorded_by_username
                    FROM paid_credit_transactions pct
                    JOIN carwash_transactions ct ON pct.carwash_transaction_id = ct.id
                    LEFT JOIN users u ON pct.recorded_by_user_id = u.id
                    WHERE pct.organization_id = :org_id
                ";
                
                if ($carwashTransactionId) {
                    $sql .= " AND pct.carwash_transaction_id = :carwash_id";
                }
                
                $sql .= " ORDER BY pct.payment_date DESC";
                
                $stmt = $pdo->prepare($sql);
                $stmt->bindParam(':org_id', $organizationId, PDO::PARAM_INT);
                
                if ($carwashTransactionId) {
                    $stmt->bindParam(':carwash_id', $carwashTransactionId, PDO::PARAM_INT);
                }
                
                $stmt->execute();
                $paymentHistory = $stmt->fetchAll(PDO::FETCH_ASSOC);
                
                echo json_encode([
                    'success' => true,
                    'payment_history' => $paymentHistory
                ]);
                
            } catch (Exception $e) {
                http_response_code(500);
                echo json_encode([
                    'success' => false,
                    'message' => 'Error fetching payment history: ' . $e->getMessage()
                ]);
            }
            break;



      case 'update_payment_method':
            try {
                // Enhanced debugging
                error_log("Update payment method started. Input: " . json_encode($input));
                
                // Verify JWT token and get organization ID
                $token = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
                if (strpos($token, 'Bearer ') === 0) {
                    $token = substr($token, 7);
                }
                
                $decoded = JWT::decode($token, new Key($secretKey, $algorithm));
                $organizationId = $decoded->organization_id;
                $userId = $decoded->user_id ?? $decoded->id ?? 1;
                
                error_log("JWT decoded. Org ID: $organizationId, User ID: $userId");
                
                // Get input data
                $transactionId = $input['transaction_id'] ?? null;
                $newPaymentMethod = $input['payment_method'] ?? null;
                $bankName = $input['bank_name'] ?? null;
                
                error_log("Raw input - Transaction ID: $transactionId, Payment Method: $newPaymentMethod, Bank Name: " . ($bankName ?? 'NULL'));
                
                // If payment method is not Bank, clear the bank name
                if ($newPaymentMethod !== 'Bank') {
                    $bankName = ''; // Use empty string instead of NULL since field is NOT NULL
                    error_log("Payment method is not Bank, setting bank name to empty string");
                }
                
                // Validate required fields
                if (!$transactionId) {
                    throw new Exception('Transaction ID is required');
                }
                
                if (!$newPaymentMethod || !in_array($newPaymentMethod, ['Cash', 'Bank', 'Credit'])) {
                    throw new Exception('Valid payment method is required (Cash, Bank, or Credit)');
                }
                
                if ($newPaymentMethod === 'Bank' && !$bankName) {
                    throw new Exception('Bank name is required for Bank payment method');
                }
                
                // Verify the transaction exists and belongs to the organization
                error_log("Checking if transaction exists...");
                $checkStmt = $pdo->prepare("
                    SELECT id, payment_method, bank_name 
                    FROM carwash_transactions 
                    WHERE id = :transaction_id AND organization_id = :org_id
                ");
                $checkStmt->bindParam(':transaction_id', $transactionId, PDO::PARAM_INT);
                $checkStmt->bindParam(':org_id', $organizationId, PDO::PARAM_INT);
                $checkStmt->execute();
                
                $transaction = $checkStmt->fetch(PDO::FETCH_ASSOC);
                if (!$transaction) {
                    error_log("Transaction not found. ID: $transactionId, Org: $organizationId");
                    throw new Exception('Transaction not found or access denied');
                }
                
                error_log("Transaction found: " . json_encode($transaction));
                
                // Update the payment method
                $updateSql = "
                    UPDATE carwash_transactions 
                    SET payment_method = :payment_method, 
                        bank_name = :bank_name
                    WHERE id = :transaction_id AND organization_id = :org_id
                ";
                
                error_log("Preparing update statement...");
                $updateStmt = $pdo->prepare($updateSql);
                $updateStmt->bindParam(':payment_method', $newPaymentMethod, PDO::PARAM_STR);
                
                // Handle empty bank name properly (field is NOT NULL in database)
                error_log("Binding bank_name value: '$bankName'");
                $updateStmt->bindParam(':bank_name', $bankName, PDO::PARAM_STR);
                
                $updateStmt->bindParam(':transaction_id', $transactionId, PDO::PARAM_INT);
                $updateStmt->bindParam(':org_id', $organizationId, PDO::PARAM_INT);
                
                error_log("Executing update statement...");
                $result = $updateStmt->execute();
                
                if (!$result) {
                    $errorInfo = $updateStmt->errorInfo();
                    error_log("SQL Error: " . json_encode($errorInfo));
                    throw new Exception('Failed to update payment method: ' . $errorInfo[2]);
                }
                
                error_log("Update successful. Rows affected: " . $updateStmt->rowCount());
                
                // Log the change for audit purposes
                error_log("Payment method updated for transaction $transactionId by user $userId: {$transaction['payment_method']} -> $newPaymentMethod");
                
                echo json_encode([
                    'success' => true,
                    'message' => 'Payment method updated successfully',
                    'old_payment_method' => $transaction['payment_method'],
                    'new_payment_method' => $newPaymentMethod,
                    'bank_name' => $bankName
                ]);
                
            } catch (Exception $e) {
                error_log("Update payment method error: " . $e->getMessage());
                http_response_code(500);
                echo json_encode([
                    'success' => false,
                    'message' => 'Error updating payment method: ' . $e->getMessage(),
                    'debug_info' => [
                        'input' => $input,
                        'error' => $e->getMessage(),
                        'trace' => $e->getTraceAsString()
                    ]
                ]);
            }
            break;





      case 'get_organization_users':
            // Only admins can view organization users
            if ($user['role'] !== 'admin') {
                http_response_code(403);
                echo json_encode(['success' => false, 'message' => 'Unauthorized: admin role required']);
                exit;
            }

            try {
                $stmt = $pdo->prepare(
                    "SELECT id, username, email, role, is_active, created_at 
                     FROM users 
                     WHERE organization_id = :orgId 
                     ORDER BY created_at DESC"
                );
                $stmt->execute([':orgId' => $organizationId]);
                $users = $stmt->fetchAll(PDO::FETCH_ASSOC);

                // Record activity
                recordActivity(
                    $pdo,
                    $loggedInUserId,
                    'view_organization_users',
                    "Admin viewed organization users list",
                    $organizationId
                );

                echo json_encode([
                    'success' => true,
                    'users' => $users
                ]);
            } catch (Exception $e) {
                http_response_code(500);
                echo json_encode([
                    'success' => false,
                    'message' => 'Error fetching users: ' . $e->getMessage()
                ]);
            }
            break;

        // Change password for any user in the organization (admin only)
        case 'change_user_password':
            // Only admins can change other users' passwords
            if ($user['role'] !== 'admin') {
                http_response_code(403);
                echo json_encode(['success' => false, 'message' => 'Unauthorized: admin role required']);
                exit;
            }

            // Required fields
            if (empty($input['user_id']) || empty($input['new_password'])) {
                http_response_code(400);
                echo json_encode(['success' => false, 'message' => 'User ID and new password are required']);
                exit;
            }

            $targetUserId = (int)$input['user_id'];
            $newPassword = $input['new_password'];

            try {
                // Verify the target user exists and belongs to the same organization
                $stmt = $pdo->prepare(
                    "SELECT id, username FROM users 
                     WHERE id = :userId AND organization_id = :orgId"
                );
                $stmt->execute([
                    ':userId' => $targetUserId,
                    ':orgId' => $organizationId
                ]);
                $targetUser = $stmt->fetch(PDO::FETCH_ASSOC);

                if (!$targetUser) {
                    http_response_code(404);
                    echo json_encode(['success' => false, 'message' => 'User not found in your organization']);
                    exit;
                }

                // Update the password
                $hashedPassword = password_hash($newPassword, PASSWORD_DEFAULT);
                $stmt = $pdo->prepare(
                    "UPDATE users SET password = :password WHERE id = :userId"
                );
                $stmt->execute([
                    ':password' => $hashedPassword,
                    ':userId' => $targetUserId
                ]);

                // Record activity
                recordActivity(
                    $pdo,
                    $loggedInUserId,
                    'password_change_admin',
                    "Admin changed password for user: {$targetUser['username']} (ID: {$targetUserId})",
                    $organizationId
                );

                echo json_encode([
                    'success' => true,
                    'message' => 'Password changed successfully'
                ]);
            } catch (Exception $e) {
                http_response_code(500);
                echo json_encode([
                    'success' => false,
                    'message' => 'Error changing password: ' . $e->getMessage()
                ]);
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
