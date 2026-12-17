import client from './axios';

export interface ItLead { first_name: string; last_name: string; email: string; username: string; language: string }

export const SETUP_STEPS = ['sites', 'areas', 'departments', 'models', 'people', 'assets'] as const;
export type SetupStep = (typeof SETUP_STEPS)[number];
export type SetupProgress = Record<SetupStep, boolean>;

/** First steps of a new installation: the system administrator appoints the IT lead, who builds the company. */
export const setupService = {
  needsItLead: async (): Promise<boolean> => (await client.get<{ pending: boolean }>('/org/setup/it-lead')).data.pending,
  /** Creates the person and the ADMIN_TI account; the temporary password comes only once. */
  appointItLead: async (lead: ItLead): Promise<{ username: string; temporary_password: string }> =>
    (await client.post<{ username: string; temporary_password: string }>('/org/setup/it-lead', lead)).data,
  /** What IT has already registered; null for an account that only manages some sites. */
  progress: async (): Promise<SetupProgress | null> => (await client.get<{ steps: SetupProgress | null }>('/org/setup/progress')).data.steps,
};
