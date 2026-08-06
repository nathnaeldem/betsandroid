import urllib.request
import urllib.parse
import json
import sys

base_url = "http://betse-central.xyz/auth.php"
username = "betsalot"
password = "032026"

print(f"Logging in as {username}...")

login_data = json.dumps({
    "username": username,
    "password": password
}).encode('utf-8')

login_req = urllib.request.Request(f"{base_url}?action=login", data=login_data, headers={'Content-Type': 'application/json', 'User-Agent': 'Mozilla/5.0'})

try:
    with urllib.request.urlopen(login_req) as response:
        login_res = json.loads(response.read().decode('utf-8'))
        token = login_res.get('token')
        org_id = login_res.get('user', {}).get('organization_id')
        print(f"Logged in successfully. Token acquired. Organization ID: {org_id}")
except Exception as e:
    print(f"Login failed: {e}")
    sys.exit(1)

actions = [
    'getProducts', 'get_vehicless', 'get_unpaid_workers', 'get_carwash_spendings',
    'get_vehicles', 'getLowStockProducts', 'get_products', 'getAnalyticsAndReports',
    'get_carwash_report', 'get_unpaid_transactions', 'get_commission_summary',
    'get_carwash_transactions', 'get_paid_commissions', 'getNewTransactions',
    'getProductOrders', 'get_daily_sales', 'get_daily_sales2', 'get_daily_carwash_transactions',
    'get_dashboard_stats', 'get_product_orders', 'get_workers', 'get_workers_with_credit',
    'getCategories'
]

all_data = {}
start_date = "2024-01-01"
end_date = "2026-05-04"

for action in actions:
    print(f"Fetching {action}...")
    url = f"{base_url}?action={action}&start_date={start_date}&end_date={end_date}"
    req = urllib.request.Request(url, headers={'Authorization': f'Bearer {token}', 'User-Agent': 'Mozilla/5.0'})
    try:
        with urllib.request.urlopen(req) as response:
            res_data = json.loads(response.read().decode('utf-8'))
            all_data[action] = res_data
    except Exception as e:
        print(f"Error fetching {action}: {e}")
        all_data[action] = f"Error: {e}"

out_path = r"c:\Users\Mr.x\betsandroid\organization_data_dump.json"
with open(out_path, 'w', encoding='utf-8') as f:
    json.dump(all_data, f, indent=4)

print(f"Data successfully dumped to {out_path}")
