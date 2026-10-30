import React, { useState, useEffect } from 'react';
import { 
  View, 
  StyleSheet, 
  ActivityIndicator, 
  Text, 
  FlatList, 
  TextInput, 
  TouchableOpacity, 
  SafeAreaView,
  Alert
} from 'react-native';
import { useAuth } from '../context/AuthContext';
import axios from 'axios';
import AsyncStorage from '@react-native-async-storage/async-storage';
import { MaterialIcons } from '@expo/vector-icons';
import ModalSelector from 'react-native-modal-selector';

const API_BASE_URL = 'https://betse-central.xyz/';

const NewTransactionsScreen = ({ navigation }) => {
  const { user } = useAuth();
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState(null);
  const [transactions, setTransactions] = useState([]);
  const [paidAmounts, setPaidAmounts] = useState({});
  const [paymentMethods, setPaymentMethods] = useState({});
  const [selectedBanks, setSelectedBanks] = useState({});
  const [partialAmounts, setPartialAmounts] = useState({});
  
  const updatePartialAmount = (transactionId, type, amount) => {
    setPartialAmounts(prev => ({
      ...prev,
      [transactionId]: {
        ...(prev[transactionId] || {}),
        [type]: amount
      }
    }));
  };

  const banks = [
    { key: 'CBE', label: 'CBE' },
    { key: 'Awash', label: 'Awash' },
    { key: 'Dashen', label: 'Dashen' },
    { key: 'Abyssinia', label: 'Abyssinia' },
    { key: 'Birhan', label: 'Birhan' },
    { key: 'Telebirr', label: 'Telebirr' },
    { key: 'Check', label: 'Check' },
  ];
  const fetchTransactions = async () => {
    setLoading(true);
    setError(null);
    try {
      const token = await AsyncStorage.getItem('token');
      const response = await axios.post(
        API_BASE_URL + 'auth.php',
        {},
        {
          params: { action: 'getNewTransactions' },
          headers: { Authorization: `Bearer ${token}` }
        }
      );

      if (response.data.success) {
        const transactionsData = response.data.transactions;
        setTransactions(transactionsData);
        
        const initialMethods = {};
        const initialBanks = {};
        transactionsData.forEach(tx => {
          initialMethods[tx.id] = tx.payment_method || 'cash';
          initialBanks[tx.id] = 'CBE';
        });
        setPaymentMethods(initialMethods);
        setSelectedBanks(initialBanks);
      } else {
        throw new Error(response.data.message || 'Failed to fetch transactions');
      }
    } catch (err) {
      setError(`Failed to load transactions: ${err.message}`);
    } finally {
      setLoading(false);
    }
  };

  useEffect(() => {
    fetchTransactions();
  }, []);

  const formatDate = dateString => {
    const options = { year: 'numeric', month: 'short', day: 'numeric', hour: '2-digit', minute: '2-digit' };
    return new Date(dateString).toLocaleDateString(undefined, options);
  };

  const formatCurrency = amount => `ETB ${Number(amount).toFixed(2)}`;

  const calculateTransactionTotal = items =>
    items.reduce((total, item) => total + item.quantity * item.unit_price, 0);

  const updatePaidAmount = (transactionId, text) => {
    setPaidAmounts(prev => ({ ...prev, [transactionId]: text }));
  };

  const updatePaymentMethod = (transactionId, method) => {
    setPaymentMethods(prev => ({ ...prev, [transactionId]: method }));
  };

  const updateSelectedBank = (transactionId, bank) => {
    setSelectedBanks(prev => ({ ...prev, [transactionId]: bank }));
  };

  const handlePay = async (transactionId) => {
    const paymentMethod = paymentMethods[transactionId] || 'cash';
    let paidAmount = paidAmounts[transactionId] || '0';
    let cashAmount = '0';
    let bankAmount = '0';
    let bankName = '';

    if (paymentMethod === 'partial') {
      cashAmount = partialAmounts[transactionId]?.cash || '0';
      bankAmount = partialAmounts[transactionId]?.bank || '0';
      bankName = selectedBanks[transactionId] || '';
      console.log(cashAmount, bankAmount, bankName);
      if ((!cashAmount || parseFloat(cashAmount) <= 0) && (!bankAmount || parseFloat(bankAmount) <= 0)) {
        Alert.alert('Invalid Amount', 'Please enter valid payment amounts for either cash or bank.');
        return;
      }
      
      if (bankAmount > 0 && !bankName) {
        Alert.alert('Bank Required', 'Please select a bank for the bank payment.');
        return;
      }
      
      paidAmount = (parseFloat(cashAmount || 0) + parseFloat(bankAmount || 0)).toString();
    } else {
      if (!paidAmount || isNaN(paidAmount) || parseFloat(paidAmount) <= 0) {
        Alert.alert('Invalid Amount', 'Please enter a valid payment amount.');
        return;
      }
      
      if (paymentMethod === 'bank') {
        bankName = selectedBanks[transactionId] || '';
        if (!bankName) {
          Alert.alert('Bank Required', 'Please select a bank for the payment.');
          return;
        }
      }
    }

    try {
      const token = await AsyncStorage.getItem('token');
      const response = await axios.post(
        API_BASE_URL + 'auth.php?action=payTransaction',
        {
          transaction_id: transactionId,
          paid_amount: parseFloat(paidAmount),
          payment_method: paymentMethod,
          bank_name: bankName
        },
        {
          headers: { Authorization: `Bearer ${token}` }
        }
      );

      if (response.data.success) {
        Alert.alert('Success', 'Payment successful!');
        fetchTransactions();
      } else {
        throw new Error(response.data.message || 'Failed to process payment');
      }
    } catch (err) {
      Alert.alert('Payment Error', `Payment failed: ${err.message}`);
    }
  };

  const renderTransaction = ({ item }) => {
    const total = calculateTransactionTotal(item.items);
    const paymentMethod = paymentMethods[item.id] || 'cash';
    const isBankPayment = paymentMethod === 'bank';
    const isPartialPayment = paymentMethod === 'partial';

    return (
      <View style={styles.card}>
        <View style={styles.cardHeader}>
          <Text style={styles.customerName}>{item.customer_name || 'Walk-in Customer'}</Text>
          <Text style={styles.date}>{formatDate(item.transaction_date)}</Text>
        </View>

        <View style={styles.cardBody}>
          {item.items.map((detail, index) => (
            <View key={index} style={styles.itemRow}>
              <Text style={styles.itemName}>{`• ${detail.product_name || `Product ID: ${detail.product_id}`}`}</Text>
              <Text style={styles.itemDetails}>{`${detail.quantity} x ${formatCurrency(detail.unit_price)}`}</Text>
            </View>
          ))}
        </View>

        <View style={styles.separator} />

        <View style={styles.cardFooter}>
          <View style={styles.totalContainer}>
            <Text style={styles.totalLabel}>Total</Text>
            <Text style={styles.totalAmount}>{formatCurrency(total)}</Text>
          </View>
          {item.unpaid_amount > 0 && (
            <View style={styles.totalContainer}>
              <Text style={styles.unpaidLabel}>Unpaid</Text>
              <Text style={styles.unpaidAmount}>{formatCurrency(item.unpaid_amount)}</Text>
            </View>
          )}
        </View>

        <View style={styles.paymentSection}>
          <View style={styles.paymentMethodOptions}>
            <TouchableOpacity 
              style={[styles.paymentMethodButton, paymentMethod === 'cash' && styles.selectedPaymentMethod]}
              onPress={() => updatePaymentMethod(item.id, 'cash')}>
              <MaterialIcons name="money" size={20} color={paymentMethod === 'cash' ? '#fff' : '#333'} />
              <Text style={[styles.paymentMethodText, paymentMethod === 'cash' && styles.selectedPaymentMethodText]}>Cash</Text>
            </TouchableOpacity>
            <TouchableOpacity 
              style={[styles.paymentMethodButton, isBankPayment && styles.selectedPaymentMethod]}
              onPress={() => updatePaymentMethod(item.id, 'bank')}>
              <MaterialIcons name="account-balance" size={20} color={isBankPayment ? '#fff' : '#333'} />
              <Text style={[styles.paymentMethodText, isBankPayment && styles.selectedPaymentMethodText]}>Bank</Text>
            </TouchableOpacity>
            {/* <TouchableOpacity 
              style={[styles.paymentMethodButton, isPartialPayment && styles.selectedPaymentMethod]}
              onPress={() => updatePaymentMethod(item.id, 'partial')}>
              <MaterialIcons name="payment" size={20} color={isPartialPayment ? '#fff' : '#333'} />
              <Text style={[styles.paymentMethodText, isPartialPayment && styles.selectedPaymentMethodText]}>Partial</Text>
            </TouchableOpacity> */}
          </View>

          {(isBankPayment || isPartialPayment) && (
            <View style={styles.bankSelectorContainer}>
              <Text style={styles.bankLabel}>Bank:</Text>
              <ModalSelector
                data={banks}
                initValue="Select a bank..."
                onChange={(option) => updateSelectedBank(item.id, option.key)}
                style={[styles.bankSelector, {flex: 1}]}
                selectStyle={styles.bankSelectorInput}
                selectTextStyle={styles.bankSelectorText}
                optionTextStyle={{color: '#333'}}
                cancelText="Cancel"
              >
                <TextInput
                  style={styles.bankSelectorInput}
                  editable={false}
                  placeholder="Select a bank..."
                  value={selectedBanks[item.id]}
                />
              </ModalSelector>
            </View>
          )}
          
          {isPartialPayment ? (
            <View style={styles.partialPaymentContainer}>
              <View style={styles.partialInputRow}>
                <Text style={styles.partialLabel}>Cash:</Text>
                <TextInput
                  style={[styles.paymentInput, {flex: 1, marginRight: 8}]}
                  placeholder="Cash amount"
                  keyboardType="numeric"
                  value={partialAmounts[item.id]?.cash || ''}
                  onChangeText={text => updatePartialAmount(item.id, 'cash', text)}
                />
              </View>
              <View style={styles.partialInputRow}>
                <Text style={styles.partialLabel}>Bank:</Text>
                <TextInput
                  style={[styles.paymentInput, {flex: 1, marginRight: 8}]}
                  placeholder="Bank amount"
                  keyboardType="numeric"
                  value={partialAmounts[item.id]?.bank || ''}
                  onChangeText={text => updatePartialAmount(item.id, 'bank', text)}
                />
              </View>
              <TouchableOpacity 
                style={[styles.payButton, {marginTop: 8}]} 
                onPress={() => handlePay(item.id)}>
                <Text style={styles.payButtonText}>Pay</Text>
              </TouchableOpacity>
            </View>
          ) : (
            <View style={styles.paymentInputContainer}>
              <TextInput
                style={styles.paymentInput}
                placeholder="Enter payment amount"
                keyboardType="numeric"
                value={paidAmounts[item.id] || ''}
                onChangeText={text => updatePaidAmount(item.id, text)}
              />
              <TouchableOpacity style={styles.payButton} onPress={() => handlePay(item.id)}>
                <Text style={styles.payButtonText}>Pay</Text>
              </TouchableOpacity>
            </View>
          )}
        </View>
      </View>
    );
  };

  if (loading) {
    return (
      <View style={styles.centerContainer}>
        <ActivityIndicator size="large" color="#007BFF" />
        <Text>Loading Transactions...</Text>
      </View>
    );
  }

  if (error) {
    return (
      <View style={styles.centerContainer}>
        <MaterialIcons name="error-outline" size={60} color="#D32F2F" />
        <Text style={styles.errorText}>{error}</Text>
        <TouchableOpacity style={styles.retryButton} onPress={fetchTransactions}>
          <Text style={styles.retryButtonText}>Retry</Text>
        </TouchableOpacity>
      </View>
    );
  }

  return (
    <SafeAreaView style={styles.container}>
      <FlatList
        data={transactions}
        renderItem={renderTransaction}
        keyExtractor={item => item.id.toString()}
        contentContainerStyle={styles.listContainer}
        ListEmptyComponent={() => (
          <View style={styles.centerContainer}>
            <Text>No new transactions found.</Text>
          </View>
        )}
      />
    </SafeAreaView>
  );
};

const styles = StyleSheet.create({
  container: {
    flex: 1,
    backgroundColor: '#F0F2F5',
  },
  listContainer: {
    padding: 10,
  },
  centerContainer: {
    flex: 1,
    justifyContent: 'center',
    alignItems: 'center',
    padding: 20,
  },
  errorText: {
    color: '#D32F2F',
    textAlign: 'center',
    fontSize: 16,
    marginTop: 10,
  },
  retryButton: {
    marginTop: 20,
    backgroundColor: '#007BFF',
    paddingVertical: 10,
    paddingHorizontal: 30,
    borderRadius: 25,
  },
  retryButtonText: {
    color: '#fff',
    fontSize: 16,
  },
  card: {
    backgroundColor: '#fff',
    borderRadius: 12,
    padding: 16,
    marginBottom: 16,
    shadowColor: '#000',
    shadowOffset: { width: 0, height: 2 },
    shadowOpacity: 0.1,
    shadowRadius: 4,
    elevation: 3,
  },
  cardHeader: {
    flexDirection: 'row',
    justifyContent: 'space-between',
    alignItems: 'center',
    marginBottom: 12,
  },
  customerName: {
    fontSize: 18,
    fontWeight: 'bold',
    color: '#333',
  },
  date: {
    fontSize: 12,
    color: '#666',
  },
  cardBody: {
    marginBottom: 12,
  },
  itemRow: {
    flexDirection: 'row',
    justifyContent: 'space-between',
    paddingVertical: 4,
  },
  itemName: {
    fontSize: 14,
    color: '#555',
  },
  itemDetails: {
    fontSize: 14,
    color: '#555',
  },
  separator: {
    height: 1,
    backgroundColor: '#E0E0E0',
    marginVertical: 12,
  },
  cardFooter: {
    marginBottom: 16,
  },
  totalContainer: {
    flexDirection: 'row',
    justifyContent: 'space-between',
    alignItems: 'center',
    marginBottom: 4,
  },
  totalLabel: {
    fontSize: 16,
    fontWeight: '500',
    color: '#333',
  },
  totalAmount: {
    fontSize: 16,
    fontWeight: 'bold',
    color: '#333',
  },
  unpaidLabel: {
    fontSize: 14,
    color: '#D32F2F',
    fontWeight: '500',
  },
  unpaidAmount: {
    fontSize: 14,
    color: '#D32F2F',
    fontWeight: 'bold',
  },
  paymentSection: {
    marginTop: 8,
  },
  paymentMethodOptions: {
    flexDirection: 'row',
    justifyContent: 'space-around',
    marginBottom: 16,
  },
  paymentMethodButton: {
    flexDirection: 'row',
    alignItems: 'center',
    paddingVertical: 10,
    paddingHorizontal: 15,
    borderRadius: 25,
    borderWidth: 1,
    borderColor: '#ddd',
    backgroundColor: '#f9f9f9',
    marginHorizontal: 4,
  },
  selectedPaymentMethod: {
    backgroundColor: '#007BFF',
    borderColor: '#007BFF',
  },
  paymentMethodText: {
    marginLeft: 8,
    fontSize: 14,
    fontWeight: '600',
    color: '#333',
  },
  selectedPaymentMethodText: {
    color: '#fff',
  },
  bankSelectorContainer: {
    flexDirection: 'row',
    alignItems: 'center',
    marginBottom: 12,
  },
  bankLabel: {
    marginRight: 10,
    fontSize: 14,
    color: '#555',
  },
  bankSelector: {
    flex: 1,
    marginBottom: 12,
  },
  partialPaymentContainer: {
    marginTop: 8,
  },
  partialInputRow: {
    flexDirection: 'row',
    alignItems: 'center',
    marginBottom: 8,
  },
  partialLabel: {
    width: 60,
    fontSize: 14,
    color: '#555',
  },
  bankSelectorInput: {
    backgroundColor: '#F0F2F5',
    borderRadius: 8,
    padding: 12,
    borderWidth: 1,
    borderColor: '#ddd',
  },
  bankSelectorText: {
    fontSize: 14,
    color: '#333',
  },
  paymentInputContainer: {
    flexDirection: 'row',
    alignItems: 'center',
  },
  paymentInput: {
    flex: 1,
    height: 48,
    borderColor: '#ddd',
    borderWidth: 1,
    borderRadius: 8,
    paddingHorizontal: 12,
    marginRight: 8,
    backgroundColor: '#fff',
  },
  payButton: {
    backgroundColor: '#28A745',
    paddingVertical: 12,
    paddingHorizontal: 20,
    borderRadius: 8,
    justifyContent: 'center',
    alignItems: 'center',
  },
  payButtonText: {
    color: '#fff',
    fontSize: 16,
    fontWeight: 'bold',
  },
});

export default NewTransactionsScreen;