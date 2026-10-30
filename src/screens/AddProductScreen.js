import React, { useState, useEffect } from 'react';
import {
  View,
  StyleSheet,
  ScrollView,
  Alert,
  TouchableOpacity,
  Text,
  Modal,
} from 'react-native';
import { Button, Input, Card } from 'react-native-elements';
import { Formik } from 'formik';
import * as Yup from 'yup';
import { useAuth } from '../context/AuthContext';
import axios from 'axios';
import axiosRetry from 'axios-retry';
import AsyncStorage from '@react-native-async-storage/async-storage';

const API_URL = 'https://betse-central.xyz/auth.php';

const productApi = axios.create({
  baseURL: API_URL,
  headers: { 'Content-Type': 'application/json' },
  timeout: 15000,
});
axiosRetry(productApi, {
  retries: 3,
  retryDelay: (count) => count * 1000,
  retryCondition: (error) =>
    axiosRetry.isNetworkError(error) || axiosRetry.isIdempotentRequestError(error),
});

const AddProductScreen = ({ navigation }) => {
  const { user } = useAuth();
  const [loading, setLoading] = useState(false);
  const [categories, setCategories] = useState([]);
  const [showCategoryModal, setShowCategoryModal] = useState(false);
  const [categoryLoading, setCategoryLoading] = useState(true);
  const [categoryError, setCategoryError] = useState(null);
  const [unauthorized, setUnauthorized] = useState(false);

  // Check admin access when component mounts
  useEffect(() => {
    if (user?.role !== 'admin') {
      setUnauthorized(true);
      Alert.alert(
        'የስልጣን እገዛ ያልተሰጠው መግቢያ',
        'ይህን ገጽ ለማየት የአስተዳዳሪ ስልጣን ያስፈልጋል።',
        [
          {
            text: 'እሺ',
            onPress: () => navigation.goBack(),
          },
        ]
      );
    }
  }, [user, navigation]);

  if (unauthorized) {
    return (
      <View style={styles.unauthorizedContainer}>
        <Text style={styles.unauthorizedText}>ይቅርታ፣ ይህን ገጽ ለማየት የሚያስፈልግ ፈቃድ የለዎትም።</Text>
      </View>
    );
  }

  // Fetch categories from API
  useEffect(() => {
    const fetchCategories = async () => {
      try {
        setCategoryLoading(true);
        const token = await AsyncStorage.getItem('token');
        const response = await productApi.get('', {
          params: { action: 'getCategories' },
          headers: { Authorization: `Bearer ${token}` }
        });
        
        if (response.data.success) {
          setCategories(response.data.data);
        } else {
          setCategoryError('Failed to load categories');
        }
      } catch (error) {
        console.error('Error fetching categories:', error);
        setCategoryError('Error loading categories. Please try again.');
      } finally {
        setCategoryLoading(false);
      }
    };

    fetchCategories();
  }, []);

  const ProductSchema = Yup.object().shape({
    name: Yup.string().required('የእቃ ስም ያስፈልጋል'),
    category: Yup.string().required('ምድብ መምረጥ አለብዎት'),
    description: Yup.string(),
    quantity: Yup.number()
      .required('ብዛት አስፈላጊ ነው')
      .positive('ብዛቱ አንፃፃፊ መሆን አለበት')
      .integer('ብዛቱ ቁጥር መሆን አለበት'),
    import_price: Yup.number()
      .required('የማምጫ ዋጋ አስፈላጊ ነው')
      .positive('የማምጫ ዋጋ አንፃፃፊ መሆን አለበት'),
    selling_price: Yup.number()
      .required('የሽያጭ ዋጋ አስፈላጊ ነው')
      .positive('የሽያጭ ዋጋ አንፃፃፊ መሆን አለበት')
      .test('is-greater', 'የሽያጭ ዋጋ ከየማምጫ ዋጋ በላይ መሆን አለበት', function (value) {
        return value > this.parent.import_price;
      }),
  });

  const handleAddProduct = async (values, { resetForm }) => {
    if (user?.role !== 'admin') {
      setUnauthorized(true);
      Alert.alert('Error', 'ምርቶችን ማከል በአድሚኖች ብቻ ይቻላል');
      return;
    }
    setLoading(true);
    try {
      const token = await AsyncStorage.getItem('token');
      if (token) {
        productApi.defaults.headers.common['Authorization'] = `Bearer ${token}`;
      } else {
        delete productApi.defaults.headers.common['Authorization'];
      }

      const payload = { ...values, status: 'in_store' };
      const res = await productApi.post('', payload, { params: { action: 'addProduct' } });

      if ([200, 201].includes(res.status)) {
        Alert.alert('ስኬት', 'በትክክል ተመዝግቧል', [
          {
            text: 'OK',
            onPress: () => {
              resetForm();
              navigation.navigate('ProductList');
            },
          },
        ]);
      } else {
        Alert.alert('ስህተት', res.data?.message || 'ምርት ማከል አልተሳካም');
      }
    } catch (err) {
      console.error(err);
      let msg = 'ምርት ማከል አልተሳካም';
      if (axios.isAxiosError(err)) {
        if (err.response) msg = err.response.data?.message || `Error: ${err.response.status}`;
        else if (err.request) msg = 'የአውታረ መረብ ችግር';
        else msg = err.message;
      }
      Alert.alert('ስህተት', msg);
    } finally {
      setLoading(false);
    }
  };

  return (
    <ScrollView style={styles.container}>
      <Card>
        <Card.Title h4>አዲስ እቃ መመዝገቢያ</Card.Title>
        <Card.Divider />

        <Formik
          initialValues={{
            name: '',
            category: '',
            description: '',
            quantity: '',
            import_price: '',
            selling_price: '',
          }}
          validationSchema={ProductSchema}
          onSubmit={handleAddProduct}
        >
          {({
            handleChange,
            handleBlur,
            handleSubmit,
            values,
            errors,
            touched,
            setFieldValue,
          }) => (
            <View>
              <Input
                label="Product Name"
                placeholder="ስም"
                onChangeText={handleChange('name')}
                onBlur={handleBlur('name')}
                value={values.name}
                errorMessage={touched.name && errors.name}
                labelStyle={{ color: 'black' }}
                placeholderTextColor="#888"
              />

              <View style={styles.inputContainer}>
                <Text style={styles.label}>ምድብ</Text>
                {categoryLoading ? (
                  <Text>Loading categories...</Text>
                ) : categoryError ? (
                  <Text style={styles.errorText}>{categoryError}</Text>
                ) : categories.length === 0 ? (
                  <Text>No categories found. Please add categories first.</Text>
                ) : (
                  <TouchableOpacity
                    style={styles.categoryButton}
                    onPress={() => setShowCategoryModal(true)}
                  >
                    <Text style={styles.categoryButtonText}>
                      {values.category || 'Select Category'}
                    </Text>
                  </TouchableOpacity>
                )}
                {touched.category && errors.category && (
                  <Text style={styles.errorText}>{errors.category}</Text>
                )}
              </View>

              <Input
                label="Description - Optional"
                placeholder="የምርቱ መግለጫ"
                onChangeText={handleChange('description')}
                onBlur={handleBlur('description')}
                value={values.description}
                multiline
                numberOfLines={3}
                labelStyle={{ color: 'black' }}
                placeholderTextColor="#888"
              />

              <Input
                label="Quantity"
                placeholder="ብዛት"
                onChangeText={handleChange('quantity')}
                onBlur={handleBlur('quantity')}
                value={values.quantity}
                keyboardType="numeric"
                errorMessage={touched.quantity && errors.quantity}
                labelStyle={{ color: 'black' }}
                placeholderTextColor="#888"
              />

              <Input
                label="Import Price"
                placeholder="የማምጫ ዋጋ"
                onChangeText={handleChange('import_price')}
                onBlur={handleBlur('import_price')}
                value={values.import_price}
                keyboardType="numeric"
                errorMessage={touched.import_price && errors.import_price}
                labelStyle={{ color: 'black' }}
                placeholderTextColor="#888"
              />

              <Input
                label="Selling Price"
                placeholder="የሽያጭ ዋጋ"
                onChangeText={handleChange('selling_price')}
                onBlur={handleBlur('selling_price')}
                value={values.selling_price}
                keyboardType="numeric"
                errorMessage={touched.selling_price && errors.selling_price}
                labelStyle={{ color: 'black' }}
                placeholderTextColor="#888"
              />

              <Button
                title="Add product"
                onPress={handleSubmit}
                buttonStyle={styles.submitButton}
                loading={loading}
                disabled={loading}
              />
              <Button
                title="Cancel"
                type="outline"
                onPress={() => navigation.goBack()}
                buttonStyle={styles.cancelButton}
                disabled={loading}
              />

              <Modal
                visible={showCategoryModal}
                transparent={true}
                animationType="slide"
                onRequestClose={() => setShowCategoryModal(false)}
              >
                <View style={styles.modalContainer}>
                  <View style={styles.modalContent}>
                    <Text style={styles.modalTitle}>Select Category</Text>
                    {categories.map((category) => (
                      <TouchableOpacity
                        key={category.id}
                        style={styles.categoryItem}
                        onPress={() => {
                          setFieldValue('category', category.name);
                          setShowCategoryModal(false);
                        }}
                      >
                        <Text>{category.name}</Text>
                        {category.description && (
                          <Text style={styles.categoryDescription}>
                            {category.description}
                          </Text>
                        )}
                      </TouchableOpacity>
                    ))}
                    <Button
                      title="Close"
                      onPress={() => setShowCategoryModal(false)}
                      buttonStyle={styles.closeButton}
                    />
                  </View>
                </View>
              </Modal>
            </View>
          )}
        </Formik>
      </Card>
    </ScrollView>
  );
};

const styles = StyleSheet.create({
  unauthorizedContainer: {
    flex: 1,
    justifyContent: 'center',
    alignItems: 'center',
    padding: 20,
    backgroundColor: '#f5f5f5',
  },
  unauthorizedText: {
    fontSize: 18,
    textAlign: 'center',
    color: '#d32f2f',
    marginBottom: 20,
  },
  container: { flex: 1, backgroundColor: '#f5f5f5' },
  label: {
    fontSize: 16,
    color: '#86939e',
    fontWeight: 'bold',
    marginBottom: 8,
    marginLeft: 10,
  },
  inputContainer: {
    marginHorizontal: 10,
    marginBottom: 15,
  },
  categoryButton: {
    borderWidth: 1,
    borderColor: '#ccc',
    padding: 10,
    borderRadius: 5,
    marginBottom: 10,
    minHeight: 44, // Better touch target
    justifyContent: 'center',
  },
  categoryButtonText: {
    fontSize: 16,
    color: '#2d3436',
  },
  errorText: { color: 'red', marginLeft: 10, marginBottom: 10, fontSize: 14 },
  modalContainer: {
    flex: 1,
    justifyContent: 'center',
    alignItems: 'center',
    backgroundColor: 'rgba(0,0,0,0.5)',
  },
  modalContent: {
    backgroundColor: 'white',
    borderRadius: 16,
    padding: 20,
    width: '90%',
    maxHeight: '70%',
  },
  modalTitle: {
    fontSize: 20,
    fontWeight: '600',
    color: '#2d3436',
    marginBottom: 15,
    textAlign: 'center',
  },
  categoryItem: {
    padding: 15,
    borderBottomWidth: 1,
    borderBottomColor: '#eee',
    width: '100%',
  },
  categoryDescription: {
    fontSize: 12,
    color: '#666',
    marginTop: 4,
  },
  closeButton: { backgroundColor: '#e74c3c', borderRadius: 12, height: 48, marginTop: 10 },
  submitButton: { backgroundColor: '#2ecc71', marginTop: 20 },
  cancelButton: { marginTop: 10 },
});

export default AddProductScreen;
