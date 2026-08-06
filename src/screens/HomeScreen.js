import React, { useState, useEffect, useCallback } from 'react';
import {
  View,
  StyleSheet,
  ScrollView,
  ActivityIndicator,
  Modal,
  TouchableOpacity,
  TextInput,
  Text as RNText
} from 'react-native';
import { Text, Button } from 'react-native-elements';
import { FlatList } from 'react-native';
import { useAuth } from '../context/AuthContext';
import { MaterialIcons } from '@expo/vector-icons';
import AsyncStorage from '@react-native-async-storage/async-storage';

const API_URL = 'https://betse-central.xyz/auth.php';

// Bank options
const banks = ['CBE', 'Awash', 'Dashen', 'Abyssinia', 'Birhan', 'Telebirr', 'Check'];

const HomeScreen = ({ navigation }) => {
  const { user, logout } = useAuth();
  const [loading, setLoading] = useState(true);
  const [showUnpaid, setShowUnpaid] = useState(false);
  const [unpaidTransactions, setUnpaidTransactions] = useState([]);
  const [loadingUnpaid, setLoadingUnpaid] = useState(false);
  const [error, setError] = useState(null);
  const [partialAmounts, setPartialAmounts] = useState({});
  const [partialErrors, setPartialErrors] = useState({});
  const [paymentMethods, setPaymentMethods] = useState({});
  const [selectedBanks, setSelectedBanks] = useState({});
  const [showLowStockModal, setShowLowStockModal] = useState(false);
const [lowStockProducts, setLowStockProducts] = useState([]);
const [categories, setCategories] = useState([]);
const [selectedCategory, setSelectedCategory] = useState('all');
const [loadingLowStock, setLoadingLowStock] = useState(false);
const [showCategoryDropdown, setShowCategoryDropdown] = useState(false);
  const [payingId, setPayingId] = useState(null);
  const [successId, setSuccessId] = useState(null);

// New function to fetch low stock products
const fetchLowStockProducts = async (categoryId = null) => {
  try {
    setLoadingLowStock(true);
    const token = await getAuthToken();
    const response = await fetch(`${API_URL}?action=getLowStockProductsWithCategories`, {
      method: 'POST',
      headers: {
        'Authorization': `Bearer ${token}`,
        'Content-Type': 'application/json'
      },
      body: JSON.stringify({
        category_id: categoryId === 'all' ? null : categoryId
      })
    });

    if (response.status === 401) {
      await logout();
      return;
    }
    const data = await response.json();
    if (data.success) {
      setLowStockProducts(data.products);
    }
  } catch (error) {
    console.error("Error fetching low stock:", error);
  } finally {
    setLoadingLowStock(false);
  }
};

// New function to fetch categories
const fetchCategories = async () => {
  try {
    const token = await getAuthToken();
    const response = await fetch(`${API_URL}?action=getCategories`, {
      headers: {
        'Authorization': `Bearer ${token}`
      }
    });
    
    if (response.status === 401) {
      await logout();
      return;
    }
    const data = await response.json();
    if (data.success) {
      setCategories(data.data);
    }
  } catch (error) {
    console.error("Error fetching categories:", error);
  }
};

// Add to useEffect to fetch categories on mount
useEffect(() => {
  fetchCategories();
}, []);

  useEffect(() => {
    const timer = setTimeout(() => {
      setLoading(false);
    }, 1500);

    return () => clearTimeout(timer);
  }, []);

  const getAuthToken = async () => {
    try {
      return await AsyncStorage.getItem('token');
    } catch (e) {
      console.error("Failed to get token from storage:", e);
      return null;
    }
  };

  const fetchUnpaidTransactions = useCallback(async () => {
    if (user?.role !== 'admin') return;
    
    setLoadingUnpaid(true);
    setError(null);
    
    try {
      const token = await getAuthToken();
      if (!token) {
        throw new Error('Authentication token not found');
      }

      const response = await fetch(`${API_URL}?action=get_unpaid_transactions`, {
        headers: {
          'Authorization': `Bearer ${token}`,
          'Content-Type': 'application/json'
        },
      });
    
      if (response.status === 401) {
        await logout();
        return;
      }
      if (!response.ok) {
        throw new Error(`Server error: ${response.status}`);
      }
    
      const data = await response.json();

      if (data && data.success && Array.isArray(data.transactions)) {
        const validUnpaid = data.transactions
          .map(tx => ({
            ...tx,
            unpaid_amount: parseFloat(tx.unpaid_amount) || 0
          }))
          .filter(tx => tx.unpaid_amount > 0);
          
        setUnpaidTransactions(validUnpaid);
        
        // Initialize payment methods and banks
        const initialMethods = {};
        const initialBanks = {};
        validUnpaid.forEach(tx => {
          initialMethods[tx.id] = 'cash';
          initialBanks[tx.id] = 'CBE';
        });
        setPaymentMethods(initialMethods);
        setSelectedBanks(initialBanks);
      } else {
        throw new Error(data.message || 'Invalid data format received from server');
      }
    } catch (error) {
            console.error("Failed to fetch unpaid transactions:", error);
      setError(error.message);
    } finally {
      setLoadingUnpaid(false);
    }
  }, [user, logout]);

  useEffect(() => {
    fetchUnpaidTransactions();
  }, [fetchUnpaidTransactions]);

  const handlePayUnpaid = async (transactionId, amount, paymentMethod, bankName) => {
    try {
      const token = await getAuthToken();
      if (!token) {
        throw new Error('Authentication token not found');
      }

      const paymentData = {
        transaction_id: transactionId,
        amount: amount,
        payment_method: paymentMethod
      };

      // Add bank name if payment method is bank
      if (paymentMethod === 'bank') {
        paymentData.bank_name = bankName;
      }

            const response = await fetch(`${API_URL}?action=pay_unpaid_amount`, {
        method: 'POST',
        headers: {
          'Authorization': `Bearer ${token}`,
          'Content-Type': 'application/json',
        },
        body: JSON.stringify(paymentData),
      });

      if (response.status === 401) {
        await logout();
        return false;
      }
      if (response.ok) {
        const result = await response.json();
        if (result && result.success) {
          setUnpaidTransactions(prev =>
            prev.map(tx =>
              tx.id === transactionId
                ? { ...tx, unpaid_amount: tx.unpaid_amount - amount }
                : tx
            ).filter(tx => tx.unpaid_amount > 0)
          );
          setError(null);
          return true;
        } else {
          throw new Error('Payment failed on server');
        }
      } else {
const errorText = await response.text();
        throw new Error(`Payment failed: ${response.status} - ${errorText}`);
      }
    } catch (error) {
      console.error("Payment error:", error);
      setError(`Payment failed: ${error.message}`);
      return false;
    }
  };

  // Update payment method for a transaction
  const updatePaymentMethod = (transactionId, method) => {
    setPaymentMethods(prev => ({ ...prev, [transactionId]: method }));
  };

  // Update selected bank for a transaction
  const updateSelectedBank = (transactionId, bank) => {
    setSelectedBanks(prev => ({ ...prev, [transactionId]: bank }));
  };

  // Handle partial payment
  const handlePayPartial = async (transactionId, unpaidAmount) => {
    const amountStr = partialAmounts[transactionId];
    if (!amountStr) {
      setPartialErrors((prev) => ({ ...prev, [transactionId]: 'Please enter a payment amount' }));
      return;
    }
    const amount = parseFloat(amountStr);
    if (isNaN(amount)) {
      setPartialErrors((prev) => ({ ...prev, [transactionId]: 'Please enter a valid number' }));
      return;
    }
    if (amount <= 0) {
      setPartialErrors((prev) => ({ ...prev, [transactionId]: 'Amount must be greater than zero' }));
      return;
    }
    if (amount > unpaidAmount) {
      setPartialErrors((prev) => ({ ...prev, [transactionId]: 'Amount cannot exceed unpaid balance' }));
      return;
    }
    setPartialErrors((prev) => ({ ...prev, [transactionId]: null }));
    setPayingId(transactionId);

    const paymentMethod = paymentMethods[transactionId] || 'cash';
    const bankName = paymentMethod === 'bank' ? selectedBanks[transactionId] : null;

    const success = await handlePayUnpaid(transactionId, amount, paymentMethod, bankName);
    setPayingId(null);

    if (success) {
      setPartialAmounts((prev) => ({ ...prev, [transactionId]: '' }));
      setSuccessId(transactionId);
      setTimeout(() => setSuccessId(null), 1500);
    }
  };

  // Handle full payment
  const handlePayFull = async (transactionId, unpaidAmount) => {
    const paymentMethod = paymentMethods[transactionId] || 'cash';
    const bankName = paymentMethod === 'bank' ? selectedBanks[transactionId] : null;
    
    await handlePayUnpaid(transactionId, unpaidAmount, paymentMethod, bankName);
  };

  if (loading) {
    return (
      <View style={styles.loadingContainer}>
        <ActivityIndicator size="large" color="#0984e3" />
        <Text style={styles.loadingText}>Loading portal...</Text>
      </View>
    );
  }

  return (
    <>
      <ScrollView contentContainerStyle={styles.container}>
        <View style={styles.header}>
        <View style={styles.headerTopRow}>
  
  <View style={styles.alertSection}>
    {/* Existing unpaid counter */}
    <TouchableOpacity 
      onPress={() => setShowLowStockModal(true)}
      style={styles.alertButton}
    >
      <MaterialIcons name="notifications" size={24} color="#e74c3c" />
      {lowStockProducts.length > 0 && (
        <View style={styles.badge}>
          <Text style={styles.badgeText}>{lowStockProducts.length}</Text>
        </View>
      )}
    </TouchableOpacity>
  </View>
</View>
          <View style={styles.headerTopRow}>
            <Text style={styles.welcomeText}>Welcome back,</Text>
            {user?.role === 'admin' && (
              <View style={styles.unpaidSection}>
                <TouchableOpacity
                  style={[
                    styles.unpaidCounterButton,
                    unpaidTransactions.length === 0 && styles.disabledButton
                  ]}
                  onPress={() => setShowUnpaid(true)}
                  disabled={loadingUnpaid || unpaidTransactions.length === 0}
                >
                  {loadingUnpaid ? (
                    <ActivityIndicator color="#e74c3c" size="small" />
                  ) : (
                    <View style={styles.unpaidCounterInner}>
                      <MaterialIcons name="monetization-on" size={20} color="#e74c3c" />
                      <Text style={styles.unpaidCounterText}>
                        {unpaidTransactions.length} Unpaid
                      </Text>
                    </View>
                  )}
                </TouchableOpacity>
                <TouchableOpacity onPress={fetchUnpaidTransactions} style={styles.refreshButton} disabled={loadingUnpaid}>
                  <MaterialIcons name="refresh" size={28} color="#2d3436" />
                </TouchableOpacity>
              </View>
            )}
          </View>
          <Text style={styles.usernameText}>{user?.username}</Text>
          <Text style={styles.roleBadge}>{user?.role?.toUpperCase()}</Text>
        </View>

        {error && (
          <View style={styles.errorContainer}>
            <MaterialIcons name="error-outline" size={24} color="#e74c3c" />
            <Text style={styles.errorText}>{error}</Text>
          </View>
        )}

        <View style={styles.card}>
          <Text style={styles.infoText}>Betselot Centeral</Text>
          <View style={styles.buttonGroup}>
            {user?.role === 'admin' ? (
              <>
                <Button
                  title="Manage Products"
                  buttonStyle={styles.primaryButton}
                  titleStyle={styles.buttonTitle}
                  icon={<MaterialIcons name="inventory" size={22} color="white" style={styles.icon} />}
                  onPress={() => navigation.navigate('ProductList')}
                />
                <Button
                  title="Bank Deposit"
                  onPress={() => navigation.navigate('BankDeposit')}
                  buttonStyle={styles.tertiaryButton}
                  titleStyle={styles.buttonTitle}
                  icon={
                    <MaterialIcons
                      name="account-balance"
                      size={24}
                      color="white"
                      style={styles.icon}
                    />
                  }
                />
                <Button
                  title="New Sale"
                  buttonStyle={styles.newSaleButton}
                  titleStyle={styles.buttonTitle}
                  icon={<MaterialIcons name="point-of-sale" size={22} color="white" style={styles.icon} />}
                  onPress={() => navigation.navigate('Sales')}
                />
                <Button
                  title="Credit Register"
                  buttonStyle={styles.creditRegisterButton}
                  titleStyle={styles.buttonTitle}
                  icon={<MaterialIcons name="credit-card" size={22} color="white" style={styles.icon} />}
                  onPress={() => navigation.navigate('CreditRegister')}
                />
                <Button
                  title="Record Spending"
                  buttonStyle={styles.recordSpendingButton}
                  titleStyle={styles.buttonTitle}
                  icon={<MaterialIcons name="money-off" size={22} color="white" style={styles.icon} />}
                  onPress={() => navigation.navigate('Spending')}
                />
                <Button
                  title="Analytics & Reports"
                  buttonStyle={styles.analyticsButton}
                  titleStyle={styles.buttonTitle}
                  icon={<MaterialIcons name="insert-chart" size={22} color="white" style={styles.icon} />}
                  onPress={() => navigation.navigate('Reports')}
                />
                <Button
                  title="User Management"
                  buttonStyle={styles.adminButton}
                  titleStyle={styles.buttonTitle}
                  icon={<MaterialIcons name="manage-accounts" size={22} color="white" style={styles.icon} />}
                  onPress={() => navigation.navigate('AdminUserManagement')}
                />
                <Button
                  title="Manage Categories"
                  buttonStyle={styles.primaryButton}
                  titleStyle={styles.buttonTitle}
                  icon={<MaterialIcons name="category" size={22} color="white" style={styles.icon} />}
                  onPress={() => navigation.navigate('CategoryManagement')}
                />
                
              </>
            ) : user?.role === 'worker' ? (
              <>
                <Button
                  title="Car wash"
                  buttonStyle={styles.carWashButton}
                  titleStyle={styles.buttonTitle}
                  icon={<MaterialIcons name="local-car-wash" size={22} color="white" style={styles.icon} />}
                  onPress={() => navigation.navigate('CarWashScreen')}
                />
                <Button
                  title="Record Car Wash Spending"
                  buttonStyle={styles.carWashSpendingButton}
                  titleStyle={styles.buttonTitle}
                  icon={<MaterialIcons name="car-repair" size={22} color="white" style={styles.icon} />}
                  onPress={() => navigation.navigate('CarWashSpendingScreen')}
                />
                
              </>
            ) : (
              <>
                <Button
                  title="Browse Products"
                  buttonStyle={styles.primaryButton}
                  titleStyle={styles.buttonTitle}
                  icon={<MaterialIcons name="storefront" size={22} color="white" style={styles.icon} />}
                  onPress={() => navigation.navigate('ProductList')}
                />
                <Button
                  title="Bank Deposit"
                  onPress={() => navigation.navigate('BankDeposit')}
                  buttonStyle={styles.tertiaryButton}
                  titleStyle={styles.buttonTitle}
                  icon={
                    <MaterialIcons
                      name="account-balance"
                      size={24}
                      color="white"
                      style={styles.icon}
                    />
                  }
                />
                <Button
                  title="New Sale"
                  buttonStyle={styles.newSaleButton}
                  titleStyle={styles.buttonTitle}
                  icon={<MaterialIcons name="point-of-sale" size={22} color="white" style={styles.icon} />}
                  onPress={() => navigation.navigate('Sales')}
                />
                <Button
                  title="Record Spending"
                  buttonStyle={styles.recordSpendingButton}
                  titleStyle={styles.buttonTitle}
                  icon={<MaterialIcons name="money-off" size={22} color="white" style={styles.icon} />}
                  onPress={() => navigation.navigate('Spending')}
                />
              </>
            )}
          </View>
        </View>

        <Button
          title="Sign Out"
          type="outline"
          buttonStyle={styles.logoutButton}
          titleStyle={styles.logoutText}
          onPress={logout}
          icon={<MaterialIcons name="logout" size={18} color="#e74c3c" style={styles.logoutIcon} />}
        />
      </ScrollView>

      {/* Payment Loading Overlay */}
      <Modal visible={!!payingId} transparent animationType="fade">
        <View style={styles.overlayContainer}>
          <View style={styles.overlayCard}>
            <ActivityIndicator size="large" color="#4f46e5" />
            <RNText style={styles.overlayText}>Processing Payment...</RNText>
            <RNText style={styles.overlaySubtext}>Please wait</RNText>
          </View>
        </View>
      </Modal>

      <Modal visible={showUnpaid} transparent animationType="slide" onRequestClose={() => setShowUnpaid(false)}>
        <View style={styles.modalContainer}>
          <View style={styles.modalContent}>
            <Text style={styles.modalTitle}>Unpaid Transactions</Text>
            {unpaidTransactions.length === 0 ? (
              <Text style={styles.noTransactionsText}>No unpaid transactions found</Text>
            ) : (
              <ScrollView style={{ width: '100%' }}>
                {unpaidTransactions.map((tx) => (
                  <UnpaidTransactionCard
                    key={tx.id}
                    transaction={tx}
                    amount={partialAmounts[tx.id] || ''}
                    error={partialErrors[tx.id]}
                    paymentMethod={paymentMethods[tx.id] || 'cash'}
                    selectedBank={selectedBanks[tx.id] || 'CBE'}
                    isPaying={payingId === tx.id}
                    isSuccess={successId === tx.id}
                    onAmountChange={(text) => {
                      setPartialAmounts((prev) => ({ ...prev, [tx.id]: text }));
                      setPartialErrors((prev) => ({ ...prev, [tx.id]: null }));
                    }}
                    onPayPartial={() => handlePayPartial(tx.id, tx.unpaid_amount)}
                    onPaymentMethodChange={(method) => updatePaymentMethod(tx.id, method)}
                    onBankChange={(bank) => updateSelectedBank(tx.id, bank)}
                  />
                ))}
              </ScrollView>
            )}
            <Button
              title="Close"
              onPress={() => setShowUnpaid(false)}
              buttonStyle={styles.modalCloseButton}
            />
          </View>
        </View>
      </Modal>
      <Modal 
  visible={showLowStockModal} 
  transparent 
  animationType="slide"
  onRequestClose={() => setShowLowStockModal(false)}
>
  <View style={styles.modalContainer}>
    <View style={styles.modalContent}>
      <Text style={styles.modalTitle}>Low Stock Alert</Text>
      
      {/* Category Filter */}
      <View style={styles.filterContainer}>
        <Text style={styles.filterLabel}>Filter by Category:</Text>
        <TouchableOpacity 
          style={styles.dropdownButton}
          onPress={() => setShowCategoryDropdown(!showCategoryDropdown)}
        >
          <Text style={styles.dropdownButtonText}>
            {selectedCategory === 'all' ? 'All Categories' : 
             categories.find(cat => cat.id === selectedCategory)?.name || 'Select Category'}
          </Text>
          <MaterialIcons 
            name={showCategoryDropdown ? 'keyboard-arrow-up' : 'keyboard-arrow-down'} 
            size={24} 
            color="#333" 
          />
        </TouchableOpacity>
        
        {showCategoryDropdown && (
          <View style={styles.dropdownContainer}>
            <FlatList
              data={[{ id: 'all', name: 'All Categories' }, ...categories]}
              keyExtractor={item => item.id.toString()}
              renderItem={({ item }) => (
                <TouchableOpacity
                  style={styles.dropdownItem}
                  onPress={() => {
                    setSelectedCategory(item.id);
                    setShowCategoryDropdown(false);
                    fetchLowStockProducts(item.id);
                  }}
                >
                  <Text style={styles.dropdownItemText}>{item.name}</Text>
                </TouchableOpacity>
              )}
              style={styles.dropdownList}
            />
          </View>
        )}
      </View>
      
      {/* Product List */}
      {loadingLowStock ? (
        <ActivityIndicator size="large" color="#0984e3" />
      ) : lowStockProducts.length === 0 ? (
        <Text style={styles.noProductsText}>No low stock products found</Text>
      ) : (
        <FlatList
          data={lowStockProducts}
          keyExtractor={item => item.id.toString()}
          renderItem={({ item }) => (
            <View style={styles.productItem}>
              <Text style={styles.productName}>{item.name}</Text>
              <View style={styles.stockInfo}>
                <Text style={styles.stockText}>
                  Stock: {item.current_stock} / Low: {item.low_stock}
                </Text>
                <Text style={styles.categoryText}>
                  {item.category_name || 'Uncategorized'}
                </Text>
              </View>
            </View>
          )}
        />
      )}
      
      <Button
        title="Close"
        onPress={() => setShowLowStockModal(false)}
        buttonStyle={styles.modalCloseButton}
      />
    </View>
  </View>
</Modal>
    </>
  );
};

const UnpaidTransactionCard = ({ 
  transaction, 
  amount, 
  error, 
  paymentMethod, 
  selectedBank,
  onAmountChange, 
  onPayPartial,
  onPaymentMethodChange,
  onBankChange,
  isPaying,
  isSuccess
}) => {
  const [nameExpanded, setNameExpanded] = useState(false);
  const dateObj = new Date(transaction.transaction_date);
  const formattedDate = dateObj.toLocaleDateString('en-US', { weekday: 'short', month: 'short', day: 'numeric' });
  const formattedTime = dateObj.toLocaleTimeString('en-US', { hour: '2-digit', minute: '2-digit' });
  const fullName = transaction.customer_name || 'Unknown Customer';
  const isLong = fullName.length > 22;

  return (
    <View style={styles.unpaidCard}>
      {/* Customer Name - full width at top */}
      <TouchableOpacity
        style={styles.nameRow}
        onPress={() => isLong && setNameExpanded(!nameExpanded)}
        activeOpacity={isLong ? 0.7 : 1}
        disabled={!isLong}
      >
        <RNText style={styles.customerNameTop} numberOfLines={nameExpanded ? 0 : 1}>
          {fullName}
        </RNText>
        {isLong && !nameExpanded && (
          <RNText style={styles.nameHint}>..</RNText>
        )}
      </TouchableOpacity>

      {/* Header: Avatar + Date + Badge */}
      <View style={styles.cardHeader}>
        <View style={styles.cardHeaderLeft}>
          <View style={styles.avatarCircle}>
            <RNText style={styles.avatarText}>
              {fullName.charAt(0).toUpperCase()}
            </RNText>
          </View>
          <RNText style={styles.transactionDate}>
            {formattedDate} · {formattedTime}
          </RNText>
        </View>
        <View style={styles.amountBadge}>
          <RNText style={styles.amountBadgeLabel}>DUE</RNText>
          <RNText style={styles.amountBadgeValue}>
            ETB {parseFloat(transaction.unpaid_amount || 0).toFixed(2)}
          </RNText>
        </View>
      </View>

      {/* Purchased Items */}
      {transaction.items && transaction.items.length > 0 && (
        <View style={styles.itemsContainer}>
          {transaction.items.map((detail, index) => (
            <View key={index} style={styles.itemRow}>
              <RNText style={styles.itemName} numberOfLines={1}>
                {detail.product_name || `Product #${detail.product_id}`}
              </RNText>
              <RNText style={styles.itemDetails}>
                {detail.quantity} × ETB {parseFloat(detail.unit_price || 0).toFixed(2)}
              </RNText>
            </View>
          ))}
        </View>
      )}

      {/* Payment Method Toggle */}
      <View style={styles.paymentMethodContainer}>
        <View style={styles.segmentedControl}>
          <TouchableOpacity
            style={[styles.segment, paymentMethod === 'cash' && styles.segmentActive]}
            onPress={() => onPaymentMethodChange('cash')}
          >
            <RNText style={[styles.segmentText, paymentMethod === 'cash' && styles.segmentTextActive]}>Cash</RNText>
          </TouchableOpacity>
          <TouchableOpacity
            style={[styles.segment, paymentMethod === 'bank' && styles.segmentActive]}
            onPress={() => onPaymentMethodChange('bank')}
          >
            <RNText style={[styles.segmentText, paymentMethod === 'bank' && styles.segmentTextActive]}>Bank</RNText>
          </TouchableOpacity>
        </View>
      </View>

      {/* Bank Selection */}
      {paymentMethod === 'bank' && (
        <View style={styles.bankSelectionContainer}>
          <ScrollView 
            horizontal 
            showsHorizontalScrollIndicator={false}
            contentContainerStyle={styles.bankScrollContainer}
          >
            {banks.map((bank) => (
              <TouchableOpacity
                key={bank}
                style={[styles.bankChip, selectedBank === bank && styles.bankChipActive]}
                onPress={() => onBankChange(bank)}
              >
                <RNText style={[styles.bankChipText, selectedBank === bank && styles.bankChipTextActive]}>
                  {bank}
                </RNText>
              </TouchableOpacity>
            ))}
          </ScrollView>
        </View>
      )}

      {/* Payment Input + Button Row */}
      <View style={styles.paymentRow}>
        <View style={styles.inputContainer}>
          <RNText style={styles.currencySymbol}>ETB</RNText>
          <TextInput
            style={styles.input}
            keyboardType="numeric"
            placeholder="0.00"
            placeholderTextColor="#cbd5e1"
            value={amount}
            onChangeText={onAmountChange}
          />
        </View>
        <TouchableOpacity
          style={[styles.payButton, isPaying && styles.payButtonLoading]}
          onPress={onPayPartial}
          activeOpacity={0.85}
          disabled={isPaying}
        >
          {isPaying ? (
            <ActivityIndicator size="small" color="#fff" />
          ) : isSuccess ? (
            <MaterialIcons name="check-circle" size={20} color="#fff" />
          ) : (
            <MaterialIcons name="arrow-forward" size={20} color="#fff" />
          )}
          <RNText style={styles.payButtonText}>
            {isPaying ? 'Paying...' : isSuccess ? 'Paid!' : 'Pay'}
          </RNText>
        </TouchableOpacity>
      </View>
      {error && <RNText style={styles.paymentError}>{error}</RNText>}
    </View>
  );
};

const styles = StyleSheet.create({
  container: {
    flexGrow: 1,
    backgroundColor: '#f8f9fa',
    padding: 24,
  },
  loadingContainer: {
    flex: 1,
    justifyContent: 'center',
    alignItems: 'center',
  },
  loadingText: {
    marginTop: 10,
    fontSize: 18,
    color: '#636e72',
  },
  header: {
    marginBottom: 32,
  },
  headerTopRow: {
    flexDirection: 'row',
    justifyContent: 'space-between',
    alignItems: 'center',
  },
  welcomeText: {
    fontSize: 28,
    color: '#2d3436',
    fontWeight: '300',
  },
  unpaidSection: {
    flexDirection: 'row',
    alignItems: 'center',
  },
    unpaidCounterButton: {
    backgroundColor: '#fde2e2',
    borderRadius: 20,
    paddingVertical: 6,
    paddingHorizontal: 12,
    borderWidth: 1,
    borderColor: '#e74c3c',
  },
  refreshButton: {
    marginLeft: 12,
    padding: 4,
  },
  disabledButton: {
    opacity: 0.6,
  },
  unpaidCounterInner: {
    flexDirection: 'row',
    alignItems: 'center',
  },
  unpaidCounterText: {
    color: '#e74c3c',
    fontWeight: 'bold',
    marginLeft: 6,
    fontSize: 14,
  },
  usernameText: {
    fontSize: 32,
    fontWeight: '600',
    color: '#2d3436',
    marginTop: 4,
  },
  roleBadge: {
    alignSelf: 'flex-start',
    backgroundColor: '#dfe6e9',
    color: '#636e72',
    paddingVertical: 4,
    paddingHorizontal: 12,
    borderRadius: 20,
    marginTop: 8,
    fontSize: 13,
    fontWeight: '500',
  },
  errorContainer: {
    flexDirection: 'row',
    alignItems: 'center',
    backgroundColor: '#fdecea',
    padding: 12,
    borderRadius: 8,
    marginBottom: 16,
  },
  errorText: {
    color: '#e74c3c',
    marginLeft: 8,
    flex: 1,
  },
  card: {
    backgroundColor: 'white',
    borderRadius: 16,
    padding: 24,
    shadowColor: '#000',
    shadowOffset: { width: 0, height: 2 },
    shadowOpacity: 0.1,
    shadowRadius: 6,
    elevation: 3,
  },
  infoText: {
    fontSize: 16,
    color: '#636e72',
    textAlign: 'center',
    marginBottom: 24,
  },
  buttonGroup: {
    gap: 16,
  },
  // Button Styles
  orderButton: {
    backgroundColor: '#27ae60', // Green
    borderRadius: 12,
    height: 56,
    paddingVertical: 8,
  },
  newTransactionButton: {
    backgroundColor: '#2980b9', // Blue
    borderRadius: 12,
    height: 56,
    paddingVertical: 8,
  },
  orderHistoryButton: {
    backgroundColor: '#16a085', // Teal
    borderRadius: 12,
    height: 56,
    paddingVertical: 8,
  },
  primaryButton: {
    backgroundColor: '#0984e3', // Royal Blue
    borderRadius: 12,
    height: 56,
    paddingVertical: 8,
  },
  newSaleButton: {
    backgroundColor: '#1abc9c', // Turquoise
    borderRadius: 12,
    height: 56,
    paddingVertical: 8,
  },
  creditRegisterButton: {
    backgroundColor: '#e67e22', // Orange
    borderRadius: 12,
    height: 56,
    paddingVertical: 8,
  },
  recordSpendingButton: {
    backgroundColor: '#7f8c8d', // Gray
    borderRadius: 12,
    height: 56,
    paddingVertical: 8,
  },
  analyticsButton: {
    backgroundColor: '#9b59b6', // Purple
    borderRadius: 10,
    marginTop: 10,
    padding: 15,
  },
  adminButton: {
    backgroundColor: '#e17055', // Coral
    borderRadius: 12,
    height: 56,
    paddingVertical: 8,
  },
  tertiaryButton: {
    backgroundColor: '#6c5ce7', // Violet
    borderRadius: 12,
    height: 56,
    paddingVertical: 8,
  },
  vehicleButton: {
    backgroundColor: '#2ecc71', // Emerald Green
    borderRadius: 12,
    height: 56,
    paddingVertical: 8,
  },
  carWashButton: {
    backgroundColor: '#3498db', // Bright Blue
    borderRadius: 12,
    height: 56,
    paddingVertical: 8,
  },
  carWashSpendingButton: {
    backgroundColor: '#d35400', // Pumpkin
    borderRadius: 12,
    height: 56,
    paddingVertical: 8,
  },
  commissionButton: {
    backgroundColor: '#f39c12', // Orange
    borderRadius: 12,
    height: 56,
    paddingVertical: 8,
  },
  buttonTitle: {
    fontWeight: '600',
    fontSize: 17,
    marginLeft: 8,
  },
  icon: {
    marginRight: 8,
  },
  logoutButton: {
    borderColor: '#e74c3c',
    borderWidth: 1,
    borderRadius: 12,
    height: 48,
    marginTop: 32,
  },
  logoutText: {
    color: '#e74c3c',
    fontWeight: '600',
  },
  logoutIcon: {
    marginRight: 8,
  },
  modalContainer: {
    flex: 1,
    justifyContent: 'center',
    alignItems: 'center',
    backgroundColor: 'rgba(0, 0, 0, 0.6)',
  },
  modalContent: {
    backgroundColor: 'white',
    padding: 20,
    borderRadius: 12,
    width: '90%',
    maxHeight: '80%',
    alignItems: 'center',
  },
  modalTitle: {
    fontSize: 20,
    fontWeight: 'bold',
    marginBottom: 20,
    color: '#2d3436',
  },
  dropdownButton: {
    flexDirection: 'row',
    alignItems: 'center',
    justifyContent: 'space-between',
    borderWidth: 1,
    borderColor: '#ccc',
    borderRadius: 4,
    padding: 12,
    marginTop: 8,
    backgroundColor: '#fff',
  },
  dropdownButtonText: {
    fontSize: 16,
    color: '#333',
  },
  dropdownContainer: {
    position: 'absolute',
    top: '100%',
    left: 0,
    right: 0,
    backgroundColor: '#fff',
    borderWidth: 1,
    borderColor: '#ccc',
    borderRadius: 4,
    marginTop: 4,
    maxHeight: 200,
    zIndex: 1000,
    elevation: 5,
  },
  dropdownList: {
    flex: 1,
  },
  dropdownItem: {
    padding: 12,
    borderBottomWidth: 1,
    borderBottomColor: '#f0f0f0',
  },
  dropdownItemText: {
    fontSize: 16,
    color: '#333',
  },
  noTransactionsText: {
    textAlign: 'center',
    fontSize: 16,
    color: '#636e72',
    marginVertical: 20,
  },
  unpaidCard: {
    backgroundColor: '#fefefe',
    borderRadius: 16,
    padding: 16,
    marginBottom: 14,
    borderWidth: 1,
    borderColor: '#e8ecf0',
    shadowColor: '#000',
    shadowOffset: { width: 0, height: 1 },
    shadowOpacity: 0.06,
    shadowRadius: 6,
    elevation: 2,
  },
  nameRow: {
    flexDirection: 'row',
    alignItems: 'center',
    marginBottom: 12,
  },
  customerNameTop: {
    fontSize: 17,
    fontWeight: '700',
    color: '#0f172a',
    flex: 1,
  },
  nameHint: {
    fontSize: 17,
    fontWeight: '700',
    color: '#94a3b8',
    marginLeft: 2,
  },
  cardHeader: {
    flexDirection: 'row',
    justifyContent: 'space-between',
    alignItems: 'center',
    marginBottom: 14,
  },
  cardHeaderLeft: {
    flexDirection: 'row',
    alignItems: 'center',
    flex: 1,
    marginRight: 12,
  },
  avatarCircle: {
    width: 40,
    height: 40,
    borderRadius: 20,
    backgroundColor: '#f0f4ff',
    justifyContent: 'center',
    alignItems: 'center',
    marginRight: 12,
  },
  avatarText: {
    fontSize: 17,
    fontWeight: '700',
    color: '#4f46e5',
  },
  transactionDate: {
    fontSize: 13,
    color: '#94a3b8',
  },
  amountBadge: {
    backgroundColor: '#fef2f2',
    borderRadius: 10,
    paddingVertical: 6,
    paddingHorizontal: 12,
    alignItems: 'center',
    borderWidth: 1,
    borderColor: '#fecaca',
  },
  amountBadgeLabel: {
    fontSize: 10,
    fontWeight: '700',
    color: '#ef4444',
    letterSpacing: 1,
    textTransform: 'uppercase',
  },
  amountBadgeValue: {
    fontSize: 15,
    fontWeight: '700',
    color: '#dc2626',
    marginTop: 1,
  },
  itemsContainer: {
    marginBottom: 14,
    paddingTop: 10,
    paddingBottom: 4,
    borderTopWidth: 1,
    borderTopColor: '#f1f5f9',
  },
  itemRow: {
    flexDirection: 'row',
    justifyContent: 'space-between',
    alignItems: 'center',
    paddingVertical: 4,
  },
  itemName: {
    fontSize: 13,
    color: '#475569',
    flex: 1,
    marginRight: 8,
  },
  itemDetails: {
    fontSize: 13,
    color: '#94a3b8',
  },
  paymentMethodContainer: {
    marginBottom: 12,
  },
  segmentedControl: {
    flexDirection: 'row',
    backgroundColor: '#f1f5f9',
    borderRadius: 10,
    padding: 3,
  },
  segment: {
    flex: 1,
    paddingVertical: 8,
    alignItems: 'center',
    borderRadius: 8,
  },
  segmentActive: {
    backgroundColor: '#ffffff',
    shadowColor: '#000',
    shadowOffset: { width: 0, height: 1 },
    shadowOpacity: 0.08,
    shadowRadius: 2,
    elevation: 1,
  },
  segmentText: {
    fontSize: 14,
    fontWeight: '500',
    color: '#94a3b8',
  },
  segmentTextActive: {
    color: '#0f172a',
    fontWeight: '600',
  },
  bankSelectionContainer: {
    marginBottom: 12,
  },
  bankScrollContainer: {
    paddingVertical: 2,
  },
  bankChip: {
    paddingVertical: 7,
    paddingHorizontal: 14,
    borderRadius: 20,
    borderWidth: 1,
    borderColor: '#e2e8f0',
    marginRight: 8,
    backgroundColor: '#f8fafc',
  },
  bankChipActive: {
    backgroundColor: '#4f46e5',
    borderColor: '#4f46e5',
  },
  bankChipText: {
    fontSize: 13,
    fontWeight: '500',
    color: '#64748b',
  },
  bankChipTextActive: {
    color: '#ffffff',
  },
  paymentRow: {
    flexDirection: 'row',
    alignItems: 'center',
  },
  inputContainer: {
    flex: 1,
    flexDirection: 'row',
    alignItems: 'center',
    borderWidth: 1,
    borderColor: '#e2e8f0',
    borderRadius: 12,
    paddingHorizontal: 12,
    backgroundColor: '#f8fafc',
    height: 46,
  },
  currencySymbol: {
    fontSize: 14,
    fontWeight: '600',
    color: '#94a3b8',
    marginRight: 6,
  },
  input: {
    flex: 1,
    height: 46,
    fontSize: 16,
    fontWeight: '500',
    color: '#0f172a',
  },
  payButton: {
    flexDirection: 'row',
    alignItems: 'center',
    backgroundColor: '#10b981',
    borderRadius: 12,
    paddingVertical: 12,
    paddingHorizontal: 20,
    marginLeft: 10,
    shadowColor: '#10b981',
    shadowOffset: { width: 0, height: 2 },
    shadowOpacity: 0.25,
    shadowRadius: 4,
    elevation: 3,
  },
  payButtonText: {
    color: '#fff',
    fontWeight: '700',
    fontSize: 15,
    marginLeft: 4,
  },
  payButtonLoading: {
    backgroundColor: '#6ee7b7',
    shadowOpacity: 0,
    elevation: 0,
  },
  paymentError: {
    color: '#ef4444',
    fontSize: 13,
    marginTop: 8,
    textAlign: 'center',
  },
  overlayContainer: {
    flex: 1,
    backgroundColor: 'rgba(0,0,0,0.4)',
    justifyContent: 'center',
    alignItems: 'center',
  },
  overlayCard: {
    backgroundColor: '#fff',
    borderRadius: 20,
    padding: 32,
    alignItems: 'center',
    shadowColor: '#000',
    shadowOffset: { width: 0, height: 8 },
    shadowOpacity: 0.15,
    shadowRadius: 24,
    elevation: 10,
  },
  overlayText: {
    fontSize: 18,
    fontWeight: '700',
    color: '#0f172a',
    marginTop: 20,
  },
  overlaySubtext: {
    fontSize: 14,
    color: '#94a3b8',
    marginTop: 6,
  },
  cancelButton: {
    backgroundColor: '#e74c3c',
    borderRadius: 8,
    paddingVertical: 8,
    flex: 1,
    marginRight: 5,
  },
  submitButton: {
    backgroundColor: '#0984e3',
    borderRadius: 8,
    paddingVertical: 8,
    flex: 1,
    marginLeft: 5,
  },
  modalCloseButton: {
    marginTop: 20,
    backgroundColor: '#0984e3',
    width: 120,
  },
  buttonRow: {
    flexDirection: 'row',
    width: '100%',
    marginTop: 10,
  },
  // New styles for payment method
  paymentMethodContainer: {
    marginBottom: 10,
  },
  radioContainer: {
    flexDirection: 'row',
    justifyContent: 'space-between',
    marginTop: 5,
  },
  paymentMethodButton: {
    flex: 1,
    padding: 10,
    marginHorizontal: 5,
    borderRadius: 5,
    borderWidth: 1,
    borderColor: '#ddd',
    alignItems: 'center',
  },
  selectedMethod: {
    backgroundColor: '#007AFF',
    borderColor: '#007AFF',
  },
  methodText: {
    color: '#000',
  },
  selectedMethodText: {
    color: '#fff',
  },
  bankSelectionContainer: {
    marginBottom: 10,
  },
  bankScrollContainer: {
    paddingVertical: 5,
  },
  bankButton: {
    padding: 10,
    marginRight: 8,
    borderRadius: 5,
    borderWidth: 1,
    borderColor: '#ddd',
  },
  selectedBank: {
    backgroundColor: '#007AFF',
    borderColor: '#007AFF',
  },
  bankText: {
    color: '#000',
  },
  selectedBankText: {
    color: '#fff',
  },
  sectionTitle: {
    fontWeight: 'bold',
    marginBottom: 5,
    color: '#2d3436',
  },
  itemsContainer: {
    marginBottom: 12,
    paddingTop: 8,
    borderTopWidth: 1,
    borderTopColor: '#f0f0f0',
  },
  itemRow: {
    flexDirection: 'row',
    justifyContent: 'space-between',
    alignItems: 'center',
    paddingVertical: 3,
  },
  itemName: {
    fontSize: 11,
    color: '#636e72',
    flex: 1,
    marginRight: 8,
  },
  itemDetails: {
    fontSize: 11,
    color: '#95a5a6',
  },
  // Add to existing styles
alertSection: {
  flexDirection: 'row',
  alignItems: 'center',
},
alertButton: {
  marginLeft: 15,
  position: 'relative',
},
badge: {
  position: 'absolute',
  top: -5,
  right: -5,
  backgroundColor: '#e74c3c',
  borderRadius: 10,
  width: 20,
  height: 20,
  justifyContent: 'center',
  alignItems: 'center',
},
badgeText: {
  color: 'white',
  fontSize: 12,
  fontWeight: 'bold',
},
filterContainer: {
  flexDirection: 'row',
  alignItems: 'center',
  marginBottom: 15,
},
filterLabel: {
  marginRight: 10,
  fontSize: 16,
},
categoryPicker: {
  flex: 1,
  height: 50,
},
productItem: {
  padding: 15,
  borderBottomWidth: 1,
  borderBottomColor: '#eee',
},
productName: {
  fontSize: 18,
  fontWeight: 'bold',
  marginBottom: 5,
},
stockInfo: {
  flexDirection: 'row',
  justifyContent: 'space-between',
},
stockText: {
  color: '#e74c3c',
  fontWeight: '500',
},
categoryText: {
  color: '#636e72',
  fontStyle: 'italic',
},
noProductsText: {
  textAlign: 'center',
  marginVertical: 20,
  fontSize: 16,
  color: '#636e72',
},
});

export default HomeScreen;