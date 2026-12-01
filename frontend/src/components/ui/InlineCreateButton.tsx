import { Button } from '@mui/material';
import AddIcon from '@mui/icons-material/Add';

/**
 * «+ Create …» inside a selector (as its no-options text) or right under it.
 * onMouseDown keeps the selector's text: a click would otherwise blur it and clear what was typed.
 */
export const InlineCreateButton = ({ label, onClick }: { label: string; onClick: () => void }) => (
  <Button size="small" startIcon={<AddIcon />} onMouseDown={(e) => e.preventDefault()} onClick={onClick}
    sx={{ textTransform: 'none', justifyContent: 'flex-start' }}>
    {label}
  </Button>
);
