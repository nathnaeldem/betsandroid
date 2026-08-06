import React, { useState, useEffect } from 'react';
import { View, Text, FlatList, StyleSheet, TouchableOpacity, Modal, TextInput, Alert, ActivityIndicator } from 'react-native';
import { Button, Card, Icon } from 'react-native-elements';
import { useFocusEffect } from '@react-navigation/native';
import { useAuth } from '../context/AuthContext';
import AsyncStorage from '@react-native-async-storage/async-storage';
import axios from 'axios';

const API_URL = 'https://betse-central.xyz/auth.php';
const api = axios.create({ baseURL: API_URL });

const CategoryManagementScreen = () => {
  const { user } = useAuth();
  const [categories, setCategories] = useState([]);
  const [loading, setLoading] = useState(true);
  const [modalVisible, setModalVisible] = useState(false);
  const [editingId, setEditingId] = useState(null);
  const [form, setForm] = useState({ name: '', description: '' });
  const [errors, setErrors] = useState({});

  // Fetch categories
  const fetchCategories = async () => {
    try {
      const token = await AsyncStorage.getItem('token');
      const response = await api.get('', {
        params: { action: 'getCategories' },
        headers: { Authorization: `Bearer ${token}` }
      });
      if (response.data.success) setCategories(response.data.data);
    } catch (error) {
      Alert.alert('Error', 'Failed to load categories');
    } finally {
      setLoading(false);
    }
  };

  useFocusEffect(
    React.useCallback(() => {
      fetchCategories();
    }, [])
  );

  // Handle form input
  const handleInputChange = (field, value) => {
    setForm({ ...form, [field]: value });
    if (errors[field]) setErrors({ ...errors, [field]: null });
  };

  // Validate form
  const validate = () => {
    const newErrors = {};
    if (!form.name.trim()) newErrors.name = 'Name is required';
    setErrors(newErrors);
    return Object.keys(newErrors).length === 0;
  };

  // Save category
  const saveCategory = async () => {
    if (!validate()) return;
    
    try {
      const token = await AsyncStorage.getItem('token');
      const action = editingId ? 'updateCategory' : 'addCategory';
      const data = editingId ? { ...form, id: editingId } : form;
      
      const response = await api.post('', data, {
        params: { action },
        headers: { Authorization: `Bearer ${token}` }
      });
      
      if (response.data.success) {
        setModalVisible(false);
        setForm({ name: '', description: '' });
        setEditingId(null);
        fetchCategories();
      }
    } catch (error) {
      Alert.alert('Error', 'Failed to save category');
    }
  };

  // Delete category
  const deleteCategory = async (id) => {
    Alert.alert(
      'Delete Category',
      'Are you sure you want to delete this category?',
      [
        { text: 'Cancel', style: 'cancel' },
        {
          text: 'Delete',
          style: 'destructive',
          onPress: async () => {
            try {
              const token = await AsyncStorage.getItem('token');
              await api.post('', 
                { id }, 
                { 
                  params: { action: 'deleteCategory' },
                  headers: { Authorization: `Bearer ${token}` }
                }
              );
              fetchCategories();
            } catch (error) {
              Alert.alert('Error', 'Failed to delete category');
            }
          },
        },
      ]
    );
  };

  // Render category item
  const renderItem = ({ item }) => (
    <Card containerStyle={styles.card}>
      <View style={styles.itemContainer}>
        <View>
          <Text style={styles.itemName}>{item.name}</Text>
          {item.description && <Text style={styles.itemDesc}>{item.description}</Text>}
        </View>
        <View style={styles.actions}>
          <TouchableOpacity onPress={() => {
            setForm({ name: item.name, description: item.description || '' });
            setEditingId(item.id);
            setModalVisible(true);
          }}>
            <Icon name="edit" color="#3498db" />
          </TouchableOpacity>
          <TouchableOpacity onPress={() => deleteCategory(item.id)}>
            <Icon name="delete" color="#e74c3c" />
          </TouchableOpacity>
        </View>
      </View>
    </Card>
  );

  if (loading) {
    return (
      <View style={styles.centered}>
        <ActivityIndicator size="large" color="#3498db" />
      </View>
    );
  }

  return (
    <View style={styles.container}>
      <FlatList
        data={categories}
        renderItem={renderItem}
        keyExtractor={item => item.id.toString()}
        contentContainerStyle={styles.list}
        ListEmptyComponent={
          <View style={styles.centered}>
            <Text>No categories found</Text>
          </View>
        }
      />

      <TouchableOpacity
        style={styles.addButton}
        onPress={() => {
          setForm({ name: '', description: '' });
          setEditingId(null);
          setModalVisible(true);
        }}
      >
        <Icon name="add" size={24} color="white" />
      </TouchableOpacity>

      <Modal
        visible={modalVisible}
        animationType="slide"
        transparent={true}
        onRequestClose={() => setModalVisible(false)}
      >
        <View style={styles.modalOverlay}>
          <View style={styles.modalContent}>
            <Text style={styles.modalTitle}>
              {editingId ? 'Edit Category' : 'Add New Category'}
            </Text>
            
            <TextInput
              style={[styles.input, errors.name && styles.inputError]}
              placeholder="Category Name"
              value={form.name}
              onChangeText={(text) => handleInputChange('name', text)}
            />
            {errors.name && <Text style={styles.errorText}>{errors.name}</Text>}

            <TextInput
              style={[styles.input, styles.textArea]}
              placeholder="Description (Optional)"
              value={form.description}
              onChangeText={(text) => handleInputChange('description', text)}
              multiline
              numberOfLines={3}
            />

            <View style={styles.modalButtons}>
              <Button
                title="Cancel"
                type="outline"
                onPress={() => setModalVisible(false)}
                buttonStyle={styles.cancelButton}
              />
              <Button
                title={editingId ? 'Update' : 'Save'}
                onPress={saveCategory}
                buttonStyle={styles.saveButton}
              />
            </View>
          </View>
        </View>
      </Modal>
    </View>
  );
};

const styles = StyleSheet.create({
  container: {
    flex: 1,
    backgroundColor: '#f5f5f5',
  },
  centered: {
    flex: 1,
    justifyContent: 'center',
    alignItems: 'center',
  },
  list: {
    padding: 10,
  },
  card: {
    borderRadius: 10,
    marginBottom: 10,
  },
  itemContainer: {
    flexDirection: 'row',
    justifyContent: 'space-between',
    alignItems: 'center',
  },
  itemName: {
    fontSize: 16,
    fontWeight: '500',
  },
  itemDesc: {
    color: '#666',
    marginTop: 4,
  },
  actions: {
    flexDirection: 'row',
    gap: 15,
  },
  addButton: {
    position: 'absolute',
    right: 20,
    bottom: 20,
    backgroundColor: '#3498db',
    width: 56,
    height: 56,
    borderRadius: 28,
    justifyContent: 'center',
    alignItems: 'center',
    elevation: 4,
  },
  modalOverlay: {
    flex: 1,
    backgroundColor: 'rgba(0,0,0,0.5)',
    justifyContent: 'center',
    padding: 20,
  },
  modalContent: {
    backgroundColor: 'white',
    borderRadius: 10,
    padding: 20,
  },
  modalTitle: {
    fontSize: 18,
    fontWeight: 'bold',
    marginBottom: 20,
    textAlign: 'center',
  },
  input: {
    borderWidth: 1,
    borderColor: '#ddd',
    borderRadius: 5,
    padding: 10,
    marginBottom: 15,
  },
  inputError: {
    borderColor: 'red',
  },
  errorText: {
    color: 'red',
    marginTop: -10,
    marginBottom: 10,
    fontSize: 12,
  },
  textArea: {
    minHeight: 80,
    textAlignVertical: 'top',
  },
  modalButtons: {
    flexDirection: 'row',
    justifyContent: 'flex-end',
    marginTop: 10,
    gap: 10,
  },
  cancelButton: {
    borderColor: '#3498db',
  },
  saveButton: {
    backgroundColor: '#3498db',
  },
});

export default CategoryManagementScreen;
