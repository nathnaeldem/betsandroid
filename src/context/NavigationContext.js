// src/context/NavigationContext.js
import React, { createContext, useContext, useRef } from 'react';

const NavigationContext = createContext();

export const NavigationProvider = ({ children }) => {
  const navigationRef = useRef();

  return (
    <NavigationContext.Provider value={{ navigationRef }}>
      {children}
    </NavigationContext.Provider>
  );
};

export const useNavigationContext = () => useContext(NavigationContext);

export const navigationRef = React.createRef();

export function navigate(name, params) {
  navigationRef.current?.navigate(name, params);
}
