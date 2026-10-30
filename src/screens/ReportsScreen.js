// File: AnalyticsReportScreen.js
import React, { useState, useEffect } from 'react';
import {
  View, 
  ScrollView, 
  StyleSheet, 
  ActivityIndicator, 
  Text,
  Text as RNText,
  TouchableOpacity,
  FlatList,
  Dimensions
} from 'react-native';
import { Card, Icon } from 'react-native-elements';
import { LineChart, PieChart } from 'react-native-chart-kit';
import DateTimePicker from '@react-native-community/datetimepicker';
import { useAuth } from '../context/AuthContext';
import axios from 'axios';
import AsyncStorage from '@react-native-async-storage/async-storage';
import { LinearGradient } from 'expo-linear-gradient';

const API_URL = 'https://betse-central.xyz/auth.php';

const analyticsApi = axios.create({ 
  baseURL: API_URL, 
  headers: { 'Content-Type': 'application/json' }, 
  timeout: 15000, 
});

const AnalyticsReportScreen = ({ navigation }) => { 
  const { user } = useAuth(); 
  const [loading, setLoading] = useState(true); 
  const [error, setError] = useState(null); 
  const [reportData, setReportData] = useState(null);
  const [startDate, setStartDate] = useState(new Date());
  const [endDate, setEndDate] = useState(new Date());
  const [showStartPicker, setShowStartPicker] = useState(false);
  const [showEndPicker, setShowEndPicker] = useState(false);
  const [expandedSections, setExpandedSections] = useState({
    sales: true,
    payments: true,
    expenses: true,
    deposits: true,
    bankBalances: true
  });
  const [expandedCategories, setExpandedCategories] = useState({});

  const toggleSection = (section) => {
    setExpandedSections(prev => ({
      ...prev,
      [section]: !prev[section]
    }));
  };

  const toggleCategory = (cat) => {
    setExpandedCategories(prev => ({
      ...prev,
      [cat]: !prev[cat]
    }));
  };

  const fetchReport = async () => { 
    setLoading(true); 
    setError(null); 
    try { 
      const token = await AsyncStorage.getItem('token'); 
      analyticsApi.defaults.headers.common['Authorization'] = `Bearer ${token}`; 

      const response = await analyticsApi.post('', {}, {
        params: { 
          action: 'getAnalyticsAndReports',
          start_date: formatDate(startDate),
          end_date: formatDate(endDate)
        } 
      });

      if (response.data.success) {
        setReportData(response.data);
      } else {
        throw new Error(response.data.message || 'Failed to fetch report');
      }
    } catch (err) { 
      console.error('Error fetching report:', err); 
      setError('Failed to load report. Please try again.'); 
    } finally { 
      setLoading(false); 
    } 
  };

  const formatDate = (date) => {
    const d = new Date(date);
    const year = d.getFullYear();
    const month = String(d.getMonth() + 1).padStart(2, '0');
    const day = String(d.getDate()).padStart(2, '0');
    return `${year}-${month}-${day}`;
  };

  const formatCurrency = (amount) => {
    return `ETB ${Number(amount).toFixed(2)}`;
  };

  const handleStartDateChange = (event, selectedDate) => {
    setShowStartPicker(false);
    if (selectedDate) {
      setStartDate(selectedDate);
    }
  };

  const handleEndDateChange = (event, selectedDate) => {
    setShowEndPicker(false);
    if (selectedDate) {
      setEndDate(selectedDate);
    }
  };

  useEffect(() => { 
    fetchReport(); 
  }, [startDate, endDate]);

  const screenWidth = Dimensions.get('window').width;

  const chartConfig = {
    backgroundGradientFrom: "#ffffff",
    backgroundGradientTo: "#f8fafc",
    color: (opacity = 1) => `rgba(51, 65, 85, ${opacity})`,
    strokeWidth: 3,
    barPercentage: 0.6,
    fillShadowGradientFrom: "#4f46e5",
    fillShadowGradientTo: "#7c3aed",
    fillShadowGradientFromOpacity: 0.3,
    fillShadowGradientToOpacity: 0.1,
    decimalPlaces: 0,
    propsForDots: {
      r: "6",
      strokeWidth: "3",
      stroke: "#4f46e5"
    },
    propsForBackgroundLines: {
      strokeDasharray: "5,5",
      stroke: "#e2e8f0",
      strokeWidth: 1
    },
    labelColor: (opacity = 1) => `rgba(71, 85, 105, ${opacity})`,
    style: {
      borderRadius: 16
    }
  };

  const renderLineChart = () => {
    if (!reportData?.daily_summary || reportData.daily_summary.length === 0) {
      return null;
    }

    const data = {
      labels: reportData.daily_summary.map(d => new Date(d.date).getDate()),
      datasets: [
        {
          data: reportData.daily_summary.map(d => Number(d.sales)),
          color: (opacity = 1) => `rgba(0, 184, 148, ${opacity})`,
          strokeWidth: 2,
        },
        {
          data: reportData.daily_summary.map(d => Number(d.expenses)),
          color: (opacity = 1) => `rgba(225, 112, 85, ${opacity})`,
          strokeWidth: 2,
        },
      ],
      legend: ["Sales", "Expenses"],
    };

    return (
      <Card containerStyle={styles.chartCard}>
        <Card.Title>Sales vs Expenses Trend</Card.Title>
        <LineChart
          data={data}
          width={screenWidth - 40}
          height={220}
          chartConfig={chartConfig}
          bezier
          style={styles.chart}
        />
      </Card>
    );
  };

  const renderPieChart = (title, chartData, colors) => {
    if (!chartData || Object.keys(chartData).length === 0) {
      return null;
    }

    const data = Object.entries(chartData).map(([name, population], index) => ({
      name,
      population: Number(population),
      color: colors[index % colors.length],
      legendFontColor: '#7F7F7F',
      legendFontSize: 15,
    }));

    return (
      <Card containerStyle={styles.chartCard}>
        <Card.Title>{title}</Card.Title>
        <PieChart
          data={data}
          width={screenWidth - 40}
          height={220}
          chartConfig={chartConfig}
          accessor={"population"}
          backgroundColor={"transparent"}
          absolute
          hasLegend={false}
        />
        <View style={styles.legendContainer}>
          {data.map(item => (
            <View key={item.name} style={styles.legendItem}>
              <View style={[styles.legendColorBox, { backgroundColor: item.color }]} />
              <Text style={styles.legendText}>{item.name}: </Text>
              <Text style={styles.legendValue}>{formatCurrency(item.population)}</Text>
            </View>
          ))}
        </View>
      </Card>
    );
  };
  
  const renderCategorySection = () => {
    const cats = reportData?.category_products;
    if (!cats || Object.keys(cats).length === 0) return null;

    const catColors = ['#4f46e5', '#0ea5e9', '#10b981', '#f59e0b', '#ef4444', '#8b5cf6', '#ec4899', '#14b8a6'];

    return (
      <Card containerStyle={styles.chartCard}>
        <Card.Title>Sales by Category</Card.Title>
        {Object.entries(cats)
          .sort((a, b) => b[1].total_profit - a[1].total_profit)
          .map(([cat, data], idx) => {
            const isExpanded = expandedCategories[cat] || false;
            const color = catColors[idx % catColors.length];
            const products = Object.entries(data.products)
              .sort((a, b) => b[1].profit - a[1].profit);

            return (
              <View key={cat} style={styles.categoryContainer}>
                <TouchableOpacity
                  style={[styles.categoryCard, { borderTopColor: color }]}
                  onPress={() => toggleCategory(cat)}
                  activeOpacity={0.7}
                >
                  <View style={styles.categoryHeader}>
                    <View style={styles.categoryTitleRow}>
                      <View style={[styles.categoryDot, { backgroundColor: color }]} />
                      <Text style={styles.categoryName}>{cat}</Text>
                    </View>
                    <Icon
                      name={isExpanded ? 'chevron-up' : 'chevron-down'}
                      type="feather"
                      size={20}
                      color="#94a3b8"
                    />
                  </View>
                  <View style={styles.categoryStatsRow}>
                    <View style={styles.categoryStatBlock}>
                      <Text style={styles.categoryStatLabel}>Sales</Text>
                      <Text style={styles.categoryStatValue}>{formatCurrency(data.total_sales)}</Text>
                    </View>
                    <View style={styles.categoryStatDivider} />
                    <View style={styles.categoryStatBlock}>
                      <Text style={styles.categoryStatLabel}>Profit</Text>
                      <Text style={[styles.categoryStatValue, { color: data.total_profit >= 0 ? '#10b981' : '#ef4444' }]}>
                        {formatCurrency(data.total_profit)}
                      </Text>
                    </View>
                  </View>
                </TouchableOpacity>

                {isExpanded && (
                  <View style={styles.productList}>
                    {products.map(([pname, pdata]) => (
                      <View key={pname} style={styles.productRow}>
                        <Text style={styles.productName}>{pname}</Text>
                        <View style={styles.productStats}>
                          <Text style={styles.productSales}>{formatCurrency(pdata.sales)}</Text>
                          <Text style={[styles.productProfit, { color: pdata.profit >= 0 ? '#10b981' : '#ef4444' }]}>
                            {formatCurrency(pdata.profit)}
                          </Text>
                        </View>
                      </View>
                    ))}
                  </View>
                )}
              </View>
            );
          })}
      </Card>
    );
  };

  const renderBalanceDetails = (details) => {
    if (!details || details.length === 0) {
      return <Text style={styles.balanceDetailText}>No transactions in this period.</Text>;
    }
    return details.map((detail, index) => {
      const desc = typeof detail === 'object' ? detail.description : detail;
      const time = typeof detail === 'object' ? detail.time : null;
      return (
        <View key={index} style={styles.balanceDetailItem}>
            <Text style={styles.balanceDetailText}>{desc}</Text>
            {time && <Text style={styles.balanceDetailTime}>{time}</Text>}
        </View>
      );
    });
  };

  const calculateTotalBankBalance = () => {
    if (!reportData?.summary?.bank_balances) return 0;
    return Object.values(reportData.summary.bank_balances).reduce((sum, balance) => sum + parseFloat(balance || 0), 0);
  };

  const renderBankBalance = (bank, balance) => {
    const details = reportData?.summary?.bank_balance_details?.[bank] || [];
    return (
      <View key={bank} style={styles.bankRow}>
        <View style={styles.bankRowHeader}>
            <Text style={styles.bankName}>{bank}</Text>
            <Text style={[styles.bankBalance, { color: balance >= 0 ? '#00b894' : '#e17055' }]}>
                {formatCurrency(balance)}
            </Text>
        </View>
        <View style={styles.balanceDetailContainer}>
            {renderBalanceDetails(details)}
        </View>
      </View>
    );
  };

  const [expandedSaleCategories, setExpandedSaleCategories] = useState({});

  const toggleSaleCategory = (cat) => {
    setExpandedSaleCategories(prev => ({
      ...prev,
      [cat]: !prev[cat]
    }));
  };

  const renderSalesByCategory = () => {
    const sales = reportData?.sales;
    if (!sales || sales.length === 0) return <Text style={styles.emptyText}>No sales in this period.</Text>;

    const grouped = {};
    sales.forEach(item => {
      const cat = item.category || 'Uncategorized';
      if (!grouped[cat]) {
        grouped[cat] = { total_sales: 0, total_profit: 0, items: [] };
      }
      grouped[cat].total_sales += parseFloat(item.item_total || 0);
      grouped[cat].total_profit += parseFloat(item.item_profit || 0);
      grouped[cat].items.push(item);
    });

    const catColors = ['#4f46e5', '#0ea5e9', '#10b981', '#f59e0b', '#ef4444', '#8b5cf6', '#ec4899', '#14b8a6'];

    return Object.entries(grouped)
      .sort((a, b) => b[1].total_profit - a[1].total_profit)
      .map(([cat, data], idx) => {
        const isExpanded = expandedSaleCategories[cat] || false;
        const color = catColors[idx % catColors.length];

        return (
          <View key={cat} style={styles.categoryContainer}>
            <TouchableOpacity
              style={[styles.categoryCard, { borderTopColor: color }]}
              onPress={() => toggleSaleCategory(cat)}
              activeOpacity={0.7}
            >
              <View style={styles.categoryHeader}>
                <View style={styles.categoryTitleRow}>
                  <View style={[styles.categoryDot, { backgroundColor: color }]} />
                  <Text style={styles.categoryName}>{cat}</Text>
                  <View style={styles.itemCountBadge}>
                    <Text style={styles.itemCountText}>{data.items.length}</Text>
                  </View>
                </View>
                <Icon
                  name={isExpanded ? 'chevron-up' : 'chevron-down'}
                  type="feather"
                  size={20}
                  color="#94a3b8"
                />
              </View>
              <View style={styles.categoryStatsRow}>
                <View style={styles.categoryStatBlock}>
                  <Text style={styles.categoryStatLabel}>Sales</Text>
                  <Text style={styles.categoryStatValue}>{formatCurrency(data.total_sales)}</Text>
                </View>
                <View style={styles.categoryStatDivider} />
                <View style={styles.categoryStatBlock}>
                  <Text style={styles.categoryStatLabel}>Profit</Text>
                  <Text style={[styles.categoryStatValue, { color: data.total_profit >= 0 ? '#10b981' : '#ef4444' }]}>
                    {formatCurrency(data.total_profit)}
                  </Text>
                </View>
              </View>
            </TouchableOpacity>

            {isExpanded && (
              <View style={styles.productList}>
                {data.items.map((item, i) => (
                  <View key={`${item.transaction_id}_${i}`} style={styles.productRow}>
                    <View style={styles.productInfo}>
                      <Text style={styles.productName}>{item.product_name}</Text>
                      <Text style={styles.productMeta}>
                        {item.quantity} x {formatCurrency(item.unit_price)} · {item.payment_method}
                        {item.bank_name ? ` (${item.bank_name})` : ''}
                      </Text>
                    </View>
                    <View style={styles.productStats}>
                      <Text style={styles.productSales}>{formatCurrency(item.item_total)}</Text>
                      <Text style={[styles.productProfit, { color: (item.item_profit || 0) >= 0 ? '#10b981' : '#ef4444' }]}>
                        {formatCurrency(item.item_profit || 0)}
                      </Text>
                    </View>
                  </View>
                ))}
              </View>
            )}
          </View>
        );
      });
  };

  const renderTransactionItem = ({ item }) => (
    <View style={styles.transactionItem}>
      <Text style={styles.productName}>{item.product_name}</Text>
      <View style={styles.transactionDetail}>
        <Text>{item.quantity} x {formatCurrency(item.unit_price)}</Text>
        <Text style={styles.itemTotal}>{formatCurrency(item.quantity * item.unit_price)}</Text>
      </View>
      <View style={styles.transactionFooter}>
        <Text style={styles.paymentMethod}>{item.payment_method} - {item.bank_name || 'Cash'}</Text>
        {item.item_unpaid > 0 && (
          <Text style={styles.unpaidAmount}>
            Unpaid: {formatCurrency(item.item_unpaid)}
          </Text>
        )}
      </View>
    </View>
  );

  const renderExpenseItem = ({ item }) => (
    <View style={styles.expenseItem}>
      <Text style={styles.expenseReason}>{item.reason}</Text>
      <View style={styles.expenseDetail}>
        <Text style={styles.expenseType}>{item.type === 'spending' ? 'Expense' : 'Order'}</Text>
        <Text style={styles.expenseAmount}>{formatCurrency(item.amount)}</Text>
      </View>
      <View style={styles.expenseFooter}>
        <Text style={styles.paymentMethod}>{item.payment_method} - {item.bank_name || 'Cash'}</Text>
      </View>
    </View>
  );

  const renderDepositItem = ({ item }) => (
    <View style={styles.depositItem}>
      <Text style={styles.depositBank}>{item.bank_name}</Text>
      <View style={styles.depositDetail}>
        <Text>{item.reference_number || 'No Ref'}</Text>
        <Text style={styles.depositAmount}>{formatCurrency(item.amount)}</Text>
      </View>
      <Text style={styles.depositDate}>{new Date(item.deposit_date).toLocaleDateString()}</Text>
    </View>
  );

  const renderPaymentRecordItem = ({ item }) => (
    <View style={styles.paymentRecordItem}>
      <Text style={styles.paymentCustomer}>{item.customer_name || 'Unknown'}</Text>
      <View style={styles.paymentDetail}>
        <Text style={styles.paymentAmount}>{formatCurrency(item.payment_amount)}</Text>
        <Text style={styles.paymentMethod}>
          {item.payment_method} {item.bank_name ? `(${item.bank_name})` : ''}
        </Text>
      </View>
      <Text style={styles.paymentDate}>
        {new Date(item.created_at).toLocaleDateString()}
      </Text>
    </View>
  );

  return ( 
    <View style={styles.container}>
    
      
      <View style={styles.dateContainer}>
        <TouchableOpacity style={styles.datePickerChip} onPress={() => setShowStartPicker(true)}>
          <Icon name="calendar" type="font-awesome" size={16} color="#4f46e5" />
          <RNText style={styles.datePickerChipText}>{startDate.toLocaleDateString('en-US', { month: 'short', day: 'numeric' })}</RNText>
        </TouchableOpacity>
        <View style={styles.dateArrow}>
          <Icon name="arrow-right" type="feather" size={16} color="#94a3b8" />
        </View>
        <TouchableOpacity style={styles.datePickerChip} onPress={() => setShowEndPicker(true)}>
          <Icon name="calendar" type="font-awesome" size={16} color="#4f46e5" />
          <RNText style={styles.datePickerChipText}>{endDate.toLocaleDateString('en-US', { month: 'short', day: 'numeric' })}</RNText>
        </TouchableOpacity>
        <TouchableOpacity style={styles.refreshButton} onPress={fetchReport}>
          <Icon name="refresh" size={18} color="#fff" />
        </TouchableOpacity>
      </View>

      {showStartPicker && (<DateTimePicker value={startDate} mode="date" onChange={handleStartDateChange} />)}
      {showEndPicker && (<DateTimePicker value={endDate} mode="date" onChange={handleEndDateChange} />)}

      {loading && (
        <View style={styles.loadingContainer}>
          <ActivityIndicator size="large" color="#3498db" />
          <Text style={styles.loadingText}>Generating report...</Text>
        </View>
      )}

      {error && !loading && (
        <View style={styles.errorContainer}>
          <Text style={styles.errorText}>{error}</Text>
          <TouchableOpacity style={styles.retryButton} onPress={fetchReport}>
            <Text style={styles.retryText}>Retry</Text>
          </TouchableOpacity>
        </View>
      )}

      {reportData && !loading && !error && (
        <ScrollView style={styles.reportContainer}>
          <RNText style={styles.dateRangeText}>
            {new Date(reportData.start_date).toLocaleDateString('en-US', { month: 'short', day: 'numeric' })} — {new Date(reportData.end_date).toLocaleDateString('en-US', { month: 'short', day: 'numeric', year: 'numeric' })}
          </RNText>

          {/* Financial Summary - Top */}
          <View style={styles.financialSummary}>
            <RNText style={styles.financialTitle}>Financial Summary</RNText>
            <View style={styles.summaryGrid}>
              <View style={[styles.summaryCard, styles.summaryCardSales]}>
                <RNText style={styles.summaryCardLabel}>Total Sales</RNText>
                <RNText style={styles.summaryCardValue}>{formatCurrency(reportData.summary.total_sales)}</RNText>
              </View>
              <View style={[styles.summaryCard, styles.summaryCardProfit]}>
                <RNText style={styles.summaryCardLabel}>Gross Profit</RNText>
                <RNText style={[styles.summaryCardValue, { color: reportData.summary.total_profit >= 0 ? '#059669' : '#dc2626' }]}>{formatCurrency(reportData.summary.total_profit)}</RNText>
              </View>
              <View style={[styles.summaryCard, styles.summaryCardExpenses]}>
                <RNText style={styles.summaryCardLabel}>Expenses</RNText>
                <RNText style={[styles.summaryCardValue, { color: '#dc2626' }]}>{formatCurrency(reportData.summary.total_expenses)}</RNText>
              </View>
              <View style={[styles.summaryCard, styles.summaryCardNet]}>
                <RNText style={styles.summaryCardLabel}>Net Income</RNText>
                <RNText style={[styles.summaryCardValue, { color: reportData.summary.net_income >= 0 ? '#059669' : '#dc2626' }]}>{formatCurrency(reportData.summary.net_income)}</RNText>
              </View>
              <View style={[styles.summaryCard, styles.summaryCardCredit]}>
                <RNText style={styles.summaryCardLabel}>Outstanding Credit</RNText>
                <RNText style={[styles.summaryCardValue, { color: '#d97706' }]}>{formatCurrency(reportData.summary.total_credit)}</RNText>
              </View>
            </View>
          </View>

          {renderLineChart()}
          {renderCategorySection()}
          {renderPieChart("Expenses by Category", reportData.summary.expense_categories, ['#d63031', '#e17055', '#ff7675', '#fab1a0', '#fd79a8'])}

          <Card containerStyle={styles.sectionCard}>
            <TouchableOpacity 
              style={styles.sectionHeader} 
              onPress={() => toggleSection('sales')}
              activeOpacity={0.8}
            >
              <View style={styles.sectionHeaderContent}>
                <Icon 
                  name={expandedSections.sales ? 'chevron-down' : 'chevron-right'} 
                  type="feather" 
                  size={20} 
                  color="#4b5563" 
                />
                <Text style={styles.sectionTitle}>Sales Transactions</Text>
                <View style={styles.countBadge}>
                  <Text style={styles.countBadgeText}>{reportData.sales.length}</Text>
                </View>
              </View>
            </TouchableOpacity>
            {expandedSections.sales && renderSalesByCategory()}
          </Card>

          <Card containerStyle={styles.sectionCard}>
            <TouchableOpacity 
              style={styles.sectionHeader} 
              onPress={() => toggleSection('bankBalances')}
              activeOpacity={0.8}
            >
              <View style={styles.sectionHeaderContent}>
                <Icon 
                  name={expandedSections.bankBalances ? 'chevron-down' : 'chevron-right'} 
                  type="feather" 
                  size={20} 
                  color="#4b5563" 
                />
                <Text style={styles.sectionTitle}>Cash & Bank Balances</Text>
              </View>
            </TouchableOpacity>
            
            {expandedSections.bankBalances && (
              <>
                <View style={styles.balanceContainer}>
                  <Text style={styles.balanceLabel}>Cash Balance:</Text>
                  <Text style={[styles.balanceValue, { color: reportData.summary.cash_balance >= 0 ? '#27ae60' : '#e74c3c' }]}>
                    {formatCurrency(reportData.summary.cash_balance)}
                  </Text>
                </View>
                
                <View style={styles.bankBalancesContainer}>
                  <View style={styles.bankBalancesHeader}>
                    <Text style={styles.subSectionTitle}>Bank Balances</Text>
                    <View style={styles.totalBankBalanceContainer}>
                      <Text style={styles.totalBankBalanceLabel}>Total: </Text>
                      <Text style={[styles.totalBankBalance, { color: calculateTotalBankBalance() >= 0 ? '#27ae60' : '#e74c3c' }]}>
                        {formatCurrency(calculateTotalBankBalance())}
                      </Text>
                    </View>
                  </View>
                  {Object.entries(reportData.summary.bank_balances).map(([bank, balance]) => 
                    renderBankBalance(bank, balance)
                  )}
                </View>
              </>
            )}
          </Card>
          
         
          
          <View style={styles.sectionCard}>
            <TouchableOpacity 
              style={styles.sectionHeader} 
              onPress={() => toggleSection('expenses')}
              activeOpacity={0.8}
            >
              <View style={styles.sectionHeaderContent}>
                <Icon 
                  name={expandedSections.expenses ? 'chevron-down' : 'chevron-right'} 
                  type="feather" 
                  size={20} 
                  color="#4b5563" 
                />
                <View style={styles.sectionTitleContainer}>
                  <Icon name="money-off" size={24} color="#ef4444" />
                  <Text style={styles.sectionTitle}>Expenses</Text>
                </View>
                <View style={[styles.countBadge, { backgroundColor: '#fef2f2' }]}>
                  <Text style={[styles.countBadgeText, { color: '#ef4444' }]}>{reportData.expenses.length}</Text>
                </View>
              </View>
            </TouchableOpacity>
            {expandedSections.expenses && (
              <FlatList 
                data={reportData.expenses} 
                renderItem={renderExpenseItem} 
                keyExtractor={(item) => `${item.type}_${item.id}`} 
                scrollEnabled={false} 
              />
            )}
          </View>
          
          <View style={styles.sectionCard}>
            <View style={styles.sectionHeader}>
              <View style={styles.sectionTitleContainer}>
                <Icon name="savings" size={24} color="#10b981" />
                <Text style={styles.sectionTitle}>Bank Deposits</Text>
              </View>
              <View style={[styles.countBadge, { backgroundColor: '#f0fdf4' }]}>
                <Text style={[styles.countBadgeText, { color: '#10b981' }]}>{reportData.deposits.length}</Text>
              </View>
            </View>
            <FlatList data={reportData.deposits} renderItem={renderDepositItem} keyExtractor={(item) => `deposit_${item.id}`} scrollEnabled={false} />
          </View>
          
          <View style={styles.sectionCard}>
            <View style={styles.sectionHeader}>
              <View style={styles.sectionTitleContainer}>
                <Icon name="payment" size={24} color="#3b82f6" />
                <Text style={styles.sectionTitle}>Payment Records</Text>
              </View>
              <View style={[styles.countBadge, { backgroundColor: '#eff6ff' }]}>
                <Text style={[styles.countBadgeText, { color: '#3b82f6' }]}>{reportData.payment_records.length}</Text>
              </View>
            </View>
            <FlatList data={reportData.payment_records} renderItem={renderPaymentRecordItem} keyExtractor={(item) => `payment_${item.id}`} scrollEnabled={false} />
          </View>
          
          <View style={styles.footerSpace} />
        </ScrollView>
      )}
    </View> 
  ); 
}; 

const styles = StyleSheet.create({
  sectionHeaderContent: {
    flexDirection: 'row',
    alignItems: 'center',
    flex: 1,
  }, 
  container: {
    flex: 1,
    backgroundColor: '#f8fafc',
  },
  
  // Header Styles
  header: {
    paddingHorizontal: 20,
    paddingTop: 20,
    paddingBottom: 16,
    backgroundColor: '#ffffff',
    borderBottomWidth: 1,
    borderBottomColor: '#e2e8f0',
  },
  screenTitle: {
    fontSize: 28,
    fontWeight: '700',
    color: '#1e293b',
    marginBottom: 4,
  },
  screenSubtitle: {
    fontSize: 16,
    color: '#64748b',
    fontWeight: '400',
  },
  
  // Date Container Styles
  dateContainer: {
    flexDirection: 'row',
    justifyContent: 'center',
    alignItems: 'center',
    marginHorizontal: 16,
    marginTop: 16,
    marginBottom: 8,
    backgroundColor: '#ffffff',
    borderRadius: 16,
    padding: 14,
    borderWidth: 1,
    borderColor: '#e8ecf0',
    shadowColor: '#000',
    shadowOffset: { width: 0, height: 1 },
    shadowOpacity: 0.04,
    shadowRadius: 4,
    elevation: 1,
  },
  datePickerChip: {
    flexDirection: 'row',
    alignItems: 'center',
    backgroundColor: '#f1f5f9',
    borderRadius: 10,
    paddingVertical: 10,
    paddingHorizontal: 14,
    gap: 8,
  },
  datePickerChipText: {
    fontSize: 14,
    fontWeight: '600',
    color: '#0f172a',
  },
  dateArrow: {
    marginHorizontal: 10,
  },
  refreshButton: {
    backgroundColor: '#4f46e5',
    borderRadius: 10,
    padding: 10,
    marginLeft: 12,
    justifyContent: 'center',
    alignItems: 'center',
  },
  
  // Summary Section Styles
  summarySection: {
    marginHorizontal: 20,
    marginBottom: 24,
  },
  sectionHeader: {
    flexDirection: 'row',
    justifyContent: 'space-between',
    alignItems: 'center',
    marginBottom: 20,
  },
  sectionTitleContainer: {
    flexDirection: 'row',
    alignItems: 'center',
  },
  sectionTitle: {
    fontSize: 22,
    fontWeight: '700',
    color: '#1e293b',
    marginLeft: 8,
    textAlign:'center'
  },
  countBadge: {
    backgroundColor: '#eff6ff',
    borderRadius: 20,
    paddingHorizontal: 12,
    paddingVertical: 6,
    minWidth: 32,
    alignItems: 'center',
    justifyContent: 'center',
  },
  countBadgeText: {
    fontSize: 14,
    fontWeight: '600',
    color: '#3b82f6',
  },
  
  // Financial Summary
  financialSummary: {
    marginBottom: 20,
  },
  financialTitle: {
    fontSize: 18,
    fontWeight: '700',
    color: '#0f172a',
    marginBottom: 14,
    textAlign: 'center',
  },
  summaryGrid: {
    flexDirection: 'row',
    flexWrap: 'wrap',
    justifyContent: 'space-between',
  },
  summaryCard: {
    width: '48%',
    borderRadius: 16,
    padding: 18,
    marginBottom: 12,
    borderWidth: 1,
    shadowColor: '#000',
    shadowOffset: { width: 0, height: 1 },
    shadowOpacity: 0.06,
    shadowRadius: 6,
    elevation: 2,
  },
  summaryCardSales: {
    backgroundColor: '#f0fdf4',
    borderColor: '#bbf7d0',
  },
  summaryCardProfit: {
    backgroundColor: '#fefce8',
    borderColor: '#fef08a',
  },
  summaryCardExpenses: {
    backgroundColor: '#fef2f2',
    borderColor: '#fecaca',
  },
  summaryCardNet: {
    backgroundColor: '#eff6ff',
    borderColor: '#bfdbfe',
  },
  summaryCardCredit: {
    backgroundColor: '#fff7ed',
    borderColor: '#fed7aa',
  },
  summaryCardLabel: {
    fontSize: 12,
    fontWeight: '600',
    color: '#64748b',
    textTransform: 'uppercase',
    letterSpacing: 0.5,
    marginBottom: 6,
  },
  summaryCardValue: {
    fontSize: 20,
    fontWeight: '700',
    color: '#0f172a',
  },
  
  // Balance Card
  balanceCard: {
    backgroundColor: '#ffffff',
    borderRadius: 16,
    padding: 20,
    marginBottom: 20,
    borderWidth: 1,
    borderColor: '#e2e8f0',
    shadowColor: '#000',
    shadowOffset: { width: 0, height: 2 },
    shadowOpacity: 0.05,
    shadowRadius: 8,
    elevation: 2,
  },
  balanceHeader: {
    flexDirection: 'row',
    alignItems: 'center',
    marginBottom: 12,
  },
  balanceTitle: {
    fontSize: 18,
    fontWeight: '600',
    color: '#1e293b',
    marginLeft: 8,
  },
  balanceAmount: {
    fontSize: 32,
    fontWeight: '700',
    marginBottom: 16,
  },
  balanceDetailContainer: {
    paddingLeft: 12,
    marginTop: 8,
    borderLeftWidth: 3,
    borderLeftColor: '#e2e8f0',
  },
  balanceDetailItem: {
    flexDirection: 'row',
    justifyContent: 'space-between',
    alignItems: 'center',
    paddingVertical: 4,
  },
  balanceDetailText: {
    fontSize: 14,
    color: '#64748b',
    fontStyle: 'italic',
    flex: 1,
  },
  balanceDetailTime: {
    fontSize: 12,
    color: '#94a3b8',
    marginLeft: 8,
  },
  
  // Bank Balances Card
  bankBalancesCard: {
    backgroundColor: '#ffffff',
    borderRadius: 16,
    padding: 20,
    borderWidth: 1,
    borderColor: '#e2e8f0',
    shadowColor: '#000',
    shadowOffset: { width: 0, height: 2 },
    shadowOpacity: 0.05,
    shadowRadius: 8,
    elevation: 2,
  },
  bankBalancesHeader: {
    flexDirection: 'row',
    alignItems: 'center',
    marginBottom: 16,
  },
  subSectionTitle: {
    fontSize: 18,
    fontWeight: '600',
    color: '#1e293b',
    marginLeft: 8,
  },
  bankRow: {
    paddingVertical: 16,
    borderBottomWidth: 1,
    borderBottomColor: '#f1f5f9',
  },
  bankRowHeader: {
    flexDirection: 'row',
    justifyContent: 'space-between',
    alignItems: 'center',
  },
  bankName: {
    fontSize: 16,
    fontWeight: '500',
    color: '#1e293b',
  },
  bankBalance: {
    fontSize: 18,
    fontWeight: '700',
    color: '#059669',
  },
  
  // Section Card
  sectionCard: {
    backgroundColor: '#ffffff',
    borderRadius: 16,
    marginHorizontal: 20,
    marginBottom: 20,
    padding: 20,
    borderWidth: 1,
    borderColor: '#e2e8f0',
    shadowColor: '#000',
    shadowOffset: { width: 0, height: 2 },
    shadowOpacity: 0.05,
    shadowRadius: 8,
    elevation: 2,
  },
  
  // Chart Styles
  chartCard: {
    backgroundColor: '#ffffff',
    borderRadius: 16,
    marginHorizontal: 20,
    marginBottom: 20,
    padding: 20,
    borderWidth: 1,
    borderColor: '#e2e8f0',
    shadowColor: '#000',
    shadowOffset: { width: 0, height: 2 },
    shadowOpacity: 0.05,
    shadowRadius: 8,
    elevation: 2,
  },
  chart: {
    marginVertical: 12,
    borderRadius: 16,
  },
  legendContainer: {
    marginTop: 20,
    paddingTop: 16,
    borderTopWidth: 1,
    borderTopColor: '#f1f5f9',
  },
  legendItem: {
    flexDirection: 'row',
    alignItems: 'center',
    marginBottom: 12,
  },
  legendColorBox: {
    width: 16,
    height: 16,
    marginRight: 12,
    borderRadius: 4,
  },
  legendText: {
    fontSize: 14,
    color: '#64748b',
    flex: 1,
  },
  legendValue: {
    fontSize: 14,
    fontWeight: '600',
    color: '#1e293b',
  },
  
  // Transaction Item Styles
  transactionItem: {
    paddingVertical: 16,
    borderBottomWidth: 1,
    borderBottomColor: '#f1f5f9',
  },
  productName: {
    fontSize: 16,
    fontWeight: '600',
    color: '#1e293b',
    marginBottom: 8,
  },
  transactionDetail: {
    flexDirection: 'row',
    justifyContent: 'space-between',
    marginBottom: 8,
  },
  itemTotal: {
    fontSize: 16,
    fontWeight: '700',
    color: '#059669',
  },
  transactionFooter: {
    flexDirection: 'row',
    justifyContent: 'space-between',
    alignItems: 'center',
  },
  paymentMethod: {
    fontSize: 14,
    color: '#64748b',
    backgroundColor: '#f8fafc',
    paddingHorizontal: 8,
    paddingVertical: 4,
    borderRadius: 6,
  },
  unpaidAmount: {
    color: '#ef4444',
    fontWeight: '600',
    fontSize: 14,
  },
  
  // Expense Item Styles
  expenseItem: {
    paddingVertical: 16,
    borderBottomWidth: 1,
    borderBottomColor: '#f1f5f9',
  },
  expenseReason: {
    fontSize: 16,
    fontWeight: '600',
    color: '#1e293b',
    marginBottom: 8,
  },
  expenseDetail: {
    flexDirection: 'row',
    justifyContent: 'space-between',
    marginBottom: 8,
  },
  expenseType: {
    fontSize: 14,
    color: '#64748b',
    backgroundColor: '#fef2f2',
    paddingHorizontal: 8,
    paddingVertical: 4,
    borderRadius: 6,
  },
  expenseAmount: {
    fontSize: 16,
    fontWeight: '700',
    color: '#ef4444',
  },
  expenseFooter: {
    flexDirection: 'row',
    justifyContent: 'flex-end',
  },
  
  // Deposit Item Styles
  depositItem: {
    paddingVertical: 16,
    borderBottomWidth: 1,
    borderBottomColor: '#f1f5f9',
  },
  depositBank: {
    fontSize: 16,
    fontWeight: '600',
    color: '#1e293b',
    marginBottom: 8,
  },
  dateRangeText: {
    textAlign: 'center',
    fontSize: 13,
    fontWeight: '500',
    color: '#94a3b8',
    marginBottom: 8,
  },
  reportContainer: {
    paddingHorizontal: 16,
  },
  depositDetail: {
    flexDirection: 'row',
    justifyContent: 'space-between',
    marginBottom: 8,
  },
  depositAmount: {
    fontSize: 16,
    fontWeight: '700',
    color: '#10b981',
  },
  depositDate: {
    fontSize: 14,
    color: '#64748b',
    textAlign: 'right',
  },
  
  // Payment Record Item Styles
  paymentRecordItem: {
    paddingVertical: 16,
    borderBottomWidth: 1,
    borderBottomColor: '#f1f5f9',
  },
  paymentCustomer: {
    fontSize: 16,
    fontWeight: '600',
    color: '#1e293b',
    marginBottom: 8,
  },
  paymentDetail: {
    flexDirection: 'row',
    justifyContent: 'space-between',
    marginBottom: 8,
  },
  paymentAmount: {
    fontSize: 16,
    fontWeight: '700',
    color: '#3b82f6',
  },
  paymentMethodText: {
    fontSize: 14,
    color: '#64748b',
    backgroundColor: '#eff6ff',
    paddingHorizontal: 8,
    paddingVertical: 4,
    borderRadius: 6,
  },
  paymentDate: {
    fontSize: 14,
    color: '#64748b',
    textAlign: 'right',
  },
  
  // Loading States
  loadingContainer: {
    flex: 1,
    justifyContent: 'center',
    alignItems: 'center',
    backgroundColor: '#f8fafc',
  },
  loadingContent: {
    alignItems: 'center',
    padding: 40,
  },
  loadingText: {
    marginTop: 20,
    fontSize: 18,
    fontWeight: '600',
    color: '#1e293b',
  },
  loadingSubtext: {
    marginTop: 8,
    fontSize: 14,
    color: '#64748b',
    textAlign: 'center',
  },
  
  // Error States
  errorContainer: {
    flex: 1,
    justifyContent: 'center',
    alignItems: 'center',
    backgroundColor: '#f8fafc',
  },
  errorContent: {
    alignItems: 'center',
    padding: 40,
  },
  errorText: {
    color: '#ef4444',
    fontSize: 18,
    fontWeight: '600',
    marginTop: 20,
    marginBottom: 30,
    textAlign: 'center',
    lineHeight: 24,
  },
  retryButton: {
    flexDirection: 'row',
    backgroundColor: '#4f46e5',
    borderRadius: 12,
    paddingVertical: 14,
    paddingHorizontal: 24,
    alignItems: 'center',
    shadowColor: '#4f46e5',
    shadowOffset: { width: 0, height: 4 },
    shadowOpacity: 0.3,
    shadowRadius: 8,
    elevation: 4,
  },
  retryIcon: {
    marginRight: 8,
  },
  retryText: {
    color: '#ffffff',
    fontWeight: '600',
    fontSize: 16,
  },
  
  // Category Section Styles
  categoryContainer: {
    marginBottom: 10,
  },
  categoryCard: {
    backgroundColor: '#ffffff',
    borderRadius: 12,
    padding: 16,
    borderTopWidth: 4,
    shadowColor: '#000',
    shadowOffset: { width: 0, height: 1 },
    shadowOpacity: 0.06,
    shadowRadius: 4,
    elevation: 2,
  },
  categoryHeader: {
    flexDirection: 'row',
    justifyContent: 'space-between',
    alignItems: 'center',
    marginBottom: 14,
  },
  categoryTitleRow: {
    flexDirection: 'row',
    alignItems: 'center',
  },
  categoryDot: {
    width: 12,
    height: 12,
    borderRadius: 6,
    marginRight: 10,
  },
  categoryName: {
    fontSize: 16,
    fontWeight: '700',
    color: '#0f172a',
  },
  categoryStatsRow: {
    flexDirection: 'row',
    alignItems: 'center',
  },
  categoryStatBlock: {
    flex: 1,
    backgroundColor: '#f8fafc',
    borderRadius: 8,
    padding: 10,
    alignItems: 'center',
  },
  categoryStatDivider: {
    width: 12,
  },
  categoryStatLabel: {
    fontSize: 11,
    color: '#94a3b8',
    fontWeight: '600',
    textTransform: 'uppercase',
    letterSpacing: 0.5,
    marginBottom: 4,
  },
  categoryStatValue: {
    fontSize: 15,
    fontWeight: '700',
    color: '#0f172a',
  },
  productList: {
    marginTop: 6,
    paddingHorizontal: 16,
    paddingVertical: 10,
    backgroundColor: '#f8fafc',
    borderRadius: 10,
    borderWidth: 1,
    borderColor: '#e2e8f0',
  },
  productRow: {
    flexDirection: 'row',
    justifyContent: 'space-between',
    alignItems: 'center',
    paddingVertical: 10,
    borderBottomWidth: 1,
    borderBottomColor: '#e2e8f0',
  },
  productName: {
    fontSize: 14,
    color: '#334155',
    fontWeight: '500',
    flex: 1,
  },
  productStats: {
    flexDirection: 'row',
    gap: 20,
    alignItems: 'center',
  },
  productSales: {
    fontSize: 13,
    color: '#64748b',
    fontWeight: '500',
    minWidth: 80,
    textAlign: 'right',
  },
  productProfit: {
    fontSize: 14,
    fontWeight: '700',
    minWidth: 80,
    textAlign: 'right',
  },
  itemCountBadge: {
    backgroundColor: '#e2e8f0',
    borderRadius: 10,
    paddingHorizontal: 8,
    paddingVertical: 2,
    marginLeft: 8,
  },
  itemCountText: {
    fontSize: 12,
    fontWeight: '600',
    color: '#475569',
  },
  productInfo: {
    flex: 1,
    marginRight: 12,
  },
  productMeta: {
    fontSize: 12,
    color: '#94a3b8',
    marginTop: 2,
  },
  emptyText: {
    textAlign: 'center',
    color: '#94a3b8',
    fontSize: 14,
    paddingVertical: 20,
  },

  // Footer
  footerSpace: {
    height: 80,
  },
});

export default AnalyticsReportScreen;
