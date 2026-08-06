import React, { useState } from 'react';
import { View, Text, StyleSheet, ActivityIndicator, TouchableOpacity, Alert, TextInput, ScrollView } from 'react-native';
import { Card, Button } from 'react-native-elements';
import AsyncStorage from '@react-native-async-storage/async-storage';
import axios from 'axios';
import moment from 'moment';
import Icon from 'react-native-vector-icons/MaterialIcons';

const API_URL = 'https://betse-central.xyz/auth.php';

// Reusable Collapsible Section Component
const CollapsibleSection = ({ title, data, renderItem, count }) => {
  const [collapsed, setCollapsed] = useState(true);

  return (
    <View style={styles.sectionContainer}>
      <TouchableOpacity style={styles.sectionHeader} onPress={() => setCollapsed(!collapsed)}>
        <Text style={styles.sectionTitle}>{`${title} (${count})`}</Text>
        <Icon name={collapsed ? 'keyboard-arrow-down' : 'keyboard-arrow-up'} size={24} color="#2d3436" />
      </TouchableOpacity>
      {!collapsed && (
        <View style={styles.sectionContent}>
          {data.length > 0 ? data.map(renderItem) : <Text style={styles.noDataText}>No data for this period.</Text>}
        </View>
      )}
    </View>
  );
};

const CarwashReportScreen = () => {
  const [fromDate, setFromDate] = useState(moment().startOf('month').format('YYYY-MM-DD'));
  const [toDate, setToDate] = useState(moment().format('YYYY-MM-DD'));
  const [loading, setLoading] = useState(false);
  const [report, setReport] = useState(null);
  const [details, setDetails] = useState(null);

  const fetchReport = async () => {
    setLoading(true);
    setReport(null);
    setDetails(null);
    try {
      const token = await AsyncStorage.getItem('token');
      const response = await axios.post(
        API_URL,
        {},
        {
          params: {
            action: 'get_carwash_report',
            from_date: fromDate,
            to_date: toDate,
          },
          headers: { Authorization: `Bearer ${token}` },
        }
      );
      if (response.data.success) {
        setReport(response.data.report);
        setDetails(response.data.details);
      } else {
        Alert.alert('Error', response.data.message || 'Failed to fetch report');
      }
    } catch (error) {
      console.error('Report fetch error:', error);
      Alert.alert('Error', 'Failed to fetch report');
    } finally {
      setLoading(false);
    }
  };

  return (
    <ScrollView style={styles.container}>
      <Card containerStyle={styles.card}>
        <Text style={styles.title}>Carwash Analytics Report</Text>
        <View style={styles.row}>
          <Text style={styles.label}>From:</Text>
          <TextInput
            style={styles.input}
            value={fromDate}
            onChangeText={setFromDate}
            placeholder="YYYY-MM-DD"
          />
        </View>
        <View style={styles.row}>
          <Text style={styles.label}>To:</Text>
          <TextInput
            style={styles.input}
            value={toDate}
            onChangeText={setToDate}
            placeholder="YYYY-MM-DD"
          />
        </View>
        <Button
          title="Fetch Report"
          onPress={fetchReport}
          buttonStyle={styles.button}
          disabled={loading}
        />
      </Card>
      {loading && <ActivityIndicator size="large" color="#0984e3" style={styles.loader} />}
      {report && (
        <Card containerStyle={styles.card}>
          <Text style={styles.metricLabel}>Total Wash:</Text>
          <Text style={styles.metricValue}>{report.total_wash} ብር</Text>

          <Text style={styles.metricLabel}>Workers Percent:</Text>
          <Text style={styles.metricValue}>{report.workers_percent} ብር</Text>

          <Text style={styles.metricLabel}>Expense:</Text>
          <Text style={styles.metricValue}>{report.expense} ብር</Text>

          <Text style={styles.metricLabel}>Net Income:</Text>
          <Text style={styles.metricValue}>{report.net_income} ብር</Text>
             
          <Text style={styles.metricLabel}>Tenth:</Text>
          <Text style={styles.metricValue}>{report.net_income * 0.1} ብር</Text>

hvgvv  
          <Text style={styles.metricLabel}>Institutional Cost:</Text>
          <Text style={styles.metricValue}>{report.institutional_cost} ብር</Text>
        </Card>
      )}
      {details && (
        <View style={{ paddingBottom: 30 }}>
          <CollapsibleSection
            title="Carwash Transactions"
            count={details.carwash_transactions.length}
            data={details.carwash_transactions}
            renderItem={(item, index) => (
              <View key={`wash-${index}`} style={styles.listItem}>
                <View style={{flex:1}}>
                  <Text style={styles.listItemMain}>{`${item.transaction_date?.slice(0,10) || item.transaction_date} - Plate: ${item.plate_number || ''}`}</Text>
                  <Text style={styles.listItemSub}>{`Washer: ${item.worker_name || item.worker_id || 'N/A'}`}</Text>
                </View>
                <Text style={styles.listItemAmount}>{`Tariff: ${item.tariff} ብር`}</Text>
              </View>
            )}
          />
          <CollapsibleSection
            title="Car Spendings"
            count={details.car_spendings.length}
            data={details.car_spendings}
            renderItem={(item, index) => (
              <View key={`spending-${index}`} style={styles.listItem}>
                <View style={{flex:1}}>
                  <Text style={styles.listItemMain}>{`${item.transaction_date?.slice(0,10) || item.transaction_date} - ${item.reason || ''}`}</Text>
                  <Text style={styles.listItemSub}>{`Category: ${item.category || ''}`}</Text>
                </View>
                <Text style={styles.listItemAmount}>{`${item.amount} ብር`}</Text>
              </View>
            )}
          />
          <CollapsibleSection
            title="Worker Credits"
            count={details.workers_credit.length}
            data={details.workers_credit}
            renderItem={(item, index) => (
              <View key={`credit-${index}`} style={styles.listItem}>
                <View style={{flex:1}}>
                  <Text style={styles.listItemMain}>{`${item.created_at?.slice(0,10) || item.created_at} - Worker: ${item.worker_name || item.worker_id || 'N/A'}`}</Text>
                  <Text style={styles.listItemSub}>{item.reason || ''}</Text>
                </View>
                <Text style={styles.listItemAmount}>{`${item.amount} ብር`}</Text>
              </View>
            )}
          />
          <CollapsibleSection
            title="Paid Worker Credits"
            count={details.paid_workers_credit.length}
            data={details.paid_workers_credit}
            renderItem={(item, index) => (
              <View key={`paid-credit-${index}`} style={styles.listItem}>
                <View style={{flex:1}}>
                  <Text style={styles.listItemMain}>{`${item.created_at?.slice(0,10) || item.created_at} - Worker: ${item.worker_name || item.worker_id || 'N/A'}`}</Text>
                  <Text style={styles.listItemSub}>{item.reason || ''}</Text>
                </View>
                <Text style={styles.listItemAmount}>{`${item.amount} ብር`}</Text>
              </View>
            )}
          />
        </View>
      )}
    </ScrollView>
  );
};

const styles = StyleSheet.create({
  container: { flex: 1, backgroundColor: '#f8f9fa' },
  card: { borderRadius: 12, marginHorizontal: 10, marginTop: 10, padding: 15 },
  title: { fontSize: 20, fontWeight: 'bold', marginBottom: 15, textAlign: 'center', color: '#2d3436' },
  row: { flexDirection: 'row', alignItems: 'center', marginBottom: 12 },
  label: { fontSize: 16, color: '#636e72', width: 60 },
  input: {
    flex: 1,
    borderWidth: 1,
    borderColor: '#dfe6e9',
    borderRadius: 6,
    padding: 8,
    backgroundColor: '#fff',
    fontSize: 16,
    marginLeft: 10,
  },
  button: { backgroundColor: '#0984e3', borderRadius: 8, marginTop: 8 },
  loader: { marginTop: 20 },
  metricLabel: { fontSize: 16, color: '#636e72', marginTop: 10 },
  metricValue: { fontSize: 18, fontWeight: 'bold', color: '#2d3436', marginBottom: 5 },
  sectionContainer: {
    marginTop: 15,
    marginHorizontal: 10,
    backgroundColor: '#fff',
    borderRadius: 8,
    overflow: 'hidden',
    borderWidth: 1,
    borderColor: '#dfe6e9',
  },
  sectionHeader: {
    flexDirection: 'row',
    justifyContent: 'space-between',
    alignItems: 'center',
    padding: 15,
    backgroundColor: '#f1f2f6',
  },
  sectionTitle: { fontSize: 16, fontWeight: 'bold', color: '#2d3436' },
  sectionContent: { padding: 15 },
  listItem: {
    flexDirection: 'row',
    justifyContent: 'space-between',
    paddingVertical: 8,
    borderBottomWidth: 1,
    borderBottomColor: '#f1f2f6',
  },
  listItemAmount: { fontWeight: 'bold' },
  noDataText: { textAlign: 'center', color: '#636e72', fontStyle: 'italic' },
});

export default CarwashReportScreen;