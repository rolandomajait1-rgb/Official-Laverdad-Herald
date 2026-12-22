import { createSlice } from '@reduxjs/toolkit';

const readStoredUser = () => {
  try {
    return JSON.parse(localStorage.getItem('user') || 'null');
  } catch {
    return null;
  }
};

const authSlice = createSlice({
  name: 'auth',
  initialState: {
    user: readStoredUser(),
    token: localStorage.getItem('auth_token') || null,
    isAuthenticated: !!localStorage.getItem('auth_token'),
  },
  reducers: {
    setCredentials: (state, action) => {
      // Add safety check for payload
      if (action.payload && typeof action.payload === 'object') {
        state.user = action.payload.user || null;
        state.token = action.payload.token || null;
        state.isAuthenticated = !!action.payload.token;
        
        if (action.payload.user) {
          localStorage.setItem('user', JSON.stringify(action.payload.user));
        }
        if (action.payload.token) {
          localStorage.setItem('auth_token', action.payload.token);
        }
      } else {
        console.warn('setCredentials called with invalid payload:', action.payload);
      }
    },
    logout: (state) => {
      state.user = null;
      state.token = null;
      state.isAuthenticated = false;
      localStorage.removeItem('user');
      localStorage.removeItem('token');
      localStorage.removeItem('auth_token');
      localStorage.removeItem('user_role');
      localStorage.removeItem('user_email');
      localStorage.removeItem('user_name');
    },
  },
});

export const { setCredentials, logout } = authSlice.actions;
export default authSlice.reducer;
