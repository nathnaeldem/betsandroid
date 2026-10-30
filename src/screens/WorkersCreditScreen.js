import React, { useState, useEffect, useCallback } from 'react';
import {
  View,
  StyleSheet,
  ScrollView,
  ActivityIndicator,
  Alert,
  TextInput,
  TouchableOpacity,
} from 'react-native';
import { Text, Button, Card, Icon } from 'react-native-elements';
import DropdownPicker from 'react-native-dropdown-picker';
import axios from 'axios';
import AsyncStorage from '@react-native-async-storage/async-storage';

const API_URL = 'https://betse-central.xyz/auth.php';

const WorkersCreditScreen = () => {
  const [workers, setWorkers] = useState([]);
  const [amount, setAmount] = useState('');
  const [paymentAmount, setPaymentAmount] = useState('');
  const [loading, setLoading] = useState(true);
  const [submitting, setSubmitting] = useState(false);
  const [paying, setPaying] = useState(false);
  const [error, setError] = useState(null);

  // Dropdown picker state
  const [openWorkerPicker, setOpenWorkerPicker] = useState(false);
  const [selectedWorker, setSelectedWorker] = useState(null);
  const [openPaymentWorkerPicker, setOpenPaymentWorkerPicker] = useState(false);
  const [selectedWorkerForPayment, setSelectedWorkerForPayment] = useState(null);
  const [workerItems, setWorkerItems] = useState([]);

  const fetchWorkers = useCallback(async () => {
    try {
      setLoading(true);
      setError(null);
            const token = await AsyncStorage.getItem('token');
      const response = await axios.get(API_URL, {
        params: { action: 'get_workers_with_credit' },
        headers: { 'Authorization': `Bearer ${token}` },
      });
      if (response.data.success) {
        setWorkers(response.data.workers);
        const formattedWorkers = response.data.workers.map(worker => ({
            label: `${worker.name} (Credit: ${parseFloat(worker.credit).toFixed(2)})`,
            value: worker.id
        }));
        setWorkerItems(formattedWorkers);
      } else {
        throw new Error(response.data.message || 'Failed to fetch workers');
      }
    } catch (err) {
      setError(err.message);
    } finally {
      setLoading(false);
    }
  }, []);

  useEffect(() => {
    fetchWorkers();
  }, [fetchWorkers]);

  const handleAddCredit = async () => {
    if (!selectedWorker || !amount) {
      Alert.alert('Error', 'Please select a worker and enter an amount.');
      return;
    }

    const creditAmount = parseFloat(amount);
    if (isNaN(creditAmount) || creditAmount <= 0) {
      Alert.alert('Error', 'Please enter a valid positive amount.');
      return;
    }

    try {
      setSubmitting(true);
            const token = await AsyncStorage.getItem('token');
      const response = await axios.post(API_URL, {
        action: 'add_worker_credit',
        worker_id: selectedWorker,
        amount: creditAmount,
      }, {
        headers: { 'Authorization': `Bearer ${token}` },
      });

      if (response.data.success) {
        Alert.alert('Success', 'Credit added successfully.');
        setAmount('');
        setSelectedWorker(null);
        fetchWorkers(); // Refresh the list
      } else {
        throw new Error(response.data.message || 'Failed to add credit');
      }
    } catch (err) {
      Alert.alert('Error', err.message);
    } finally {
      setSubmitting(false);
    }
  };

  const handlePayCredit = async () => {
    if (!selectedWorkerForPayment || !paymentAmount) {
      Alert.alert('Error', 'Please select a worker and enter an amount to pay.');
      return;
    }

    const payAmount = parseFloat(paymentAmount);
    if (isNaN(payAmount) || payAmount <= 0) {
      Alert.alert('Error', 'Please enter a valid positive amount.');
      return;
    }

    const worker = workers.find(w => w.id === selectedWorkerForPayment);
    if (worker && payAmount > worker.credit) {
        Alert.alert('Error', 'Payment amount cannot be greater than the outstanding credit.');
        return;
    }

    try {
      setPaying(true);
      const token = await AsyncStorage.getItem('token');
      const response = await axios.post(API_URL, {
        action: 'pay_worker_credit',
        worker_id: selectedWorkerForPayment,
        amount: payAmount,
      }, {
        headers: { 'Authorization': `Bearer ${token}` },
      });

      if (response.data.success) {
        Alert.alert('Success', 'Credit paid successfully.');
        setPaymentAmount('');
        setSelectedWorkerForPayment(null);
        fetchWorkers(); // Refresh the list
      } else {
        throw new Error(response.data.message || 'Failed to pay credit');
      }
    } catch (err) {
      Alert.alert('Error', err.message);
    } finally {
      setPaying(false);
    }
  };

  if (loading) {
    return (
      <View style={styles.centered}>
        <ActivityIndicator size="large" />
      </View>
    );
  }

  if (error) {
    return (
      <View style={styles.centered}>
        <Text style={styles.errorText}>{error}</Text>
        <Button title="Retry" onPress={fetchWorkers} />
      </View>
    );
  }

  return (
    <ScrollView style={styles.container}>
      <Card containerStyle={styles.card}>
        <Card.Title style={styles.cardTitle}>Add Worker Credit</Card.Title>
        <Card.Divider />
        <View style={[styles.pickerContainer, { zIndex: 1000 }]}>
            <DropdownPicker
                open={openWorkerPicker}
                value={selectedWorker}
                items={workerItems}
                setOpen={setOpenWorkerPicker}
                setValue={setSelectedWorker}
                setItems={setWorkerItems}
                placeholder="Select a Worker..."
                containerStyle={styles.dropdownContainer}
                style={styles.dropdownStyle}
                itemStyle={styles.dropdownItemStyle}
                dropDownContainerStyle={styles.dropDownContainerStyle}
                searchable={true}
                searchPlaceholder="Search for a worker..."
                listMode="MODAL"
            />
        </View>

        <TextInput
          style={styles.input}
          placeholder="Enter amount"
          keyboardType="numeric"
          value={amount}
          onChangeText={setAmount}
        />

        <Button
          title="Add Credit"
          onPress={handleAddCredit}
          loading={submitting}
          disabled={submitting}
          buttonStyle={styles.button}
          icon={<Icon name="add" color="#fff" style={{ marginRight: 10 }} />}
        />
      </Card>

      <Card containerStyle={styles.card}>
        <Card.Title style={styles.cardTitle}>Pay Worker Credit</Card.Title>
        <Card.Divider />
        <View style={[styles.pickerContainer, { zIndex: 500 }]}>
            <DropdownPicker
                open={openPaymentWorkerPicker}
                value={selectedWorkerForPayment}
                items={workerItems}
                setOpen={setOpenPaymentWorkerPicker}
                setValue={setSelectedWorkerForPayment}
                setItems={setWorkerItems}
                placeholder="Select a Worker to Pay..."
                containerStyle={styles.dropdownContainer}
                style={styles.dropdownStyle}
                itemStyle={styles.dropdownItemStyle}
                dropDownContainerStyle={styles.dropDownContainerStyle}
                searchable={true}
                searchPlaceholder="Search for a worker..."
                listMode="MODAL"
            />
        </View>

        <TextInput
          style={styles.input}
          placeholder="Enter amount to pay"
          keyboardType="numeric"
          value={paymentAmount}
          onChangeText={setPaymentAmount}
        />

        <Button
          title="Pay Credit"
          onPress={handlePayCredit}
          loading={paying}
          disabled={paying}
          buttonStyle={{...styles.button, backgroundColor: '#d9534f'}}
          icon={<Icon name="money-off" color="#fff" style={{ marginRight: 10 }} />}
        />
      </Card>

      <Card containerStyle={styles.card}>
          <Card.Title style={styles.cardTitle}>Workers Credit Overview</Card.Title>
          <Card.Divider />
          {workers.map((worker) => (
              <View key={worker.id} style={styles.workerRow}>
                  <Text style={styles.workerName}>{worker.name}</Text>
                  <Text style={styles.workerCredit}>ETB {parseFloat(worker.credit).toFixed(2)}</Text>
              </View>
          ))}
      </Card>
    </ScrollView>
  );
};

const styles = StyleSheet.create({
  container: {
    flex: 1,
    backgroundColor: '#f4f6f8',
  },
  centered: {
    flex: 1,
    justifyContent: 'center',
    alignItems: 'center',
  },
  card: {
    borderRadius: 10,
    margin: 15,
  },
  cardTitle: {
      fontSize: 18,
      fontWeight: 'bold',
      textAlign: 'left',
  },
  pickerContainer: {
    borderWidth: 1,
    borderColor: '#ccc',
    borderRadius: 5,
    marginBottom: 15,
  },
  dropdownContainer: {
    height: 50,
  },
  dropdownStyle: {
    backgroundColor: '#fafafa',
    borderColor: '#ccc',
  },
  dropdownItemStyle: {
    justifyContent: 'flex-start',
  },
  dropDownContainerStyle: {
    backgroundColor: '#fafafa',
    borderColor: '#ccc',
  },
  input: {
    borderWidth: 1,
    borderColor: '#ccc',
    borderRadius: 5,
    padding: 15,
    marginBottom: 15,
    fontSize: 16,
  },
  button: {
    borderRadius: 5,
    padding: 15,
  },
  errorText: {
    color: 'red',
    marginBottom: 15,
    textAlign: 'center'
  },
  workerRow: {
      flexDirection: 'row',
      justifyContent: 'space-between',
      paddingVertical: 12,
      borderBottomWidth: 1,
      borderBottomColor: '#eee',
  },
  workerName: {
      fontSize: 16,
  },
  workerCredit: {
      fontSize: 16,
      fontWeight: 'bold',
  }
});

export default WorkersCreditScreen;
