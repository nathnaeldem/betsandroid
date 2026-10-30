$baseUrl = "https://betse-central.xyz/auth.php"
$username = "betsalot"
$password = "032026"

$loginBody = @{
    username = $username
    password = $password
} | ConvertTo-Json

Write-Host "Logging in as $username..."
try {
    $loginRes = Invoke-RestMethod -Uri "$baseUrl?action=login" -Method Post -Body $loginBody -ContentType "application/json" -UserAgent "Mozilla/5.0"
    $token = $loginRes.token
    $orgId = $loginRes.user.organization_id
    Write-Host "Logged in successfully. Token acquired. Organization ID: $orgId"
} catch {
    Write-Host "Login failed: $_"
    exit
}

# List of all endpoints that might return data
$actions = @(
    'getProducts', 'get_vehicless', 'get_unpaid_workers', 'get_carwash_spendings',
    'get_vehicles', 'getLowStockProducts', 'get_products', 'getAnalyticsAndReports',
    'get_carwash_report', 'get_unpaid_transactions', 'get_commission_summary',
    'get_carwash_transactions', 'get_paid_commissions', 'getNewTransactions',
    'getProductOrders', 'get_daily_sales', 'get_daily_sales2', 'get_daily_carwash_transactions',
    'get_dashboard_stats', 'get_product_orders', 'get_workers', 'get_workers_with_credit',
    'getCategories'
)

$allData = @{}
$headers = @{
    "Authorization" = "Bearer $token"
    "User-Agent" = "Mozilla/5.0"
}

$startDate = "2024-01-01"
$endDate = "2026-05-04"

foreach ($action in $actions) {
    Write-Host "Fetching $action..."
    try {
        $url = "$baseUrl?action=$action&start_date=$startDate&end_date=$endDate"
        $res = Invoke-RestMethod -Uri $url -Method Get -Headers $headers
        $allData[$action] = $res
    } catch {
        Write-Host "Error fetching $action : $_"
        $allData[$action] = "Error: $_"
    }
}

$outPath = "c:\Users\Mr.x\betsandroid\organization_data_dump.json"
$allData | ConvertTo-Json -Depth 15 | Out-File -FilePath $outPath -Encoding utf8
Write-Host "Data successfully dumped to $outPath"
