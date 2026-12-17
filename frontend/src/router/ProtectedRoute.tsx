import { Navigate, Outlet } from 'react-router-dom';
import { Box, CircularProgress } from '@mui/material';
import { useAuth } from '../context/auth-context';
import type { ExtraFunction, UserRole } from '../types/auth';
import { canReach } from '../utils/roles';

interface Props {
  allowedRoles: UserRole[];
  /** Additional functions that also open it. */
  functions?: ExtraFunction[];
  /** Roles that do not get in even with the function: the screen shows more than what it gives. */
  except?: UserRole[];
}

export const ProtectedRoute = ({ allowedRoles, functions, except }: Props) => {
  const { user, isAuthenticated, isLoading } = useAuth();

  if (isLoading) {
    return (
      <Box sx={{ display: 'flex', justifyContent: 'center', p: 4 }}>
        <CircularProgress size={28} />
      </Box>
    );
  }

  if (!isAuthenticated || !user) {
    return <Navigate to="/login" replace />;
  }

  if (!canReach(user, allowedRoles, functions) || except?.includes(user.role)) {
    return <Navigate to="/" replace />;
  }

  return <Outlet />;
};
