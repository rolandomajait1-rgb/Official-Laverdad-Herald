import { Navigate } from 'react-router-dom';
import { getAuthToken, getUserRole } from '../utils/auth';

const ProtectedRoute = ({ children, allowedRoles }) => {
  if (!getAuthToken()) {
    return <Navigate to="/login" replace />;
  }

  if (allowedRoles && !allowedRoles.includes(getUserRole())) {
    return <Navigate to="/home" replace />;
  }

  return children;
};

export default ProtectedRoute;
