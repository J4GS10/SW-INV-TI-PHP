import client from '../../api/axios';

export interface SystemConfig {
    SYS_Nombre_Empresa: string;
    SYS_Color_Primario: string;
    SYS_Color_Secundario: string;
    SYS_Color_Fondo: string;
    SYS_Logo_URL?: string | null;
    SYS_Idioma_Defecto: string;
    SYS_Codigo_Formulario?: string;
    SYS_Ciudad?: string;
    /** Porcentaje del tamaño base del logo (50–250). */
    SYS_Logo_Tamano?: number | string;
    /** Dirección por la que se entra (https://inventario.empresa.com): la usan los QR de las etiquetas. */
    SYS_URL_Publica?: string | null;
    /** Nombre con que firma el sistema: correos, su asunto, la app autenticadora y la pestaña. Vacío: «Inventario TI». */
    SYS_Nombre_Sistema?: string | null;
    /** La dirección del servidor, que se usa mientras SYS_URL_Publica está vacía (solo lectura). */
    url_publica_servidor?: string;
}

export const configService = {
    /**
     * Obtiene la configuración pública del sistema (sin autenticación requerida)
     */
    getConfig: async (): Promise<SystemConfig> => {
        const response = await client.get<SystemConfig>('/gov/config');
        return response.data;
    },

    uploadLogo: async (file: File): Promise<SystemConfig> => {
        const form = new FormData();
        form.append('file', file);
        return (await client.post<SystemConfig>('/gov/config/logo', form)).data;
    },

    /** Si el MFA es obligatorio y si este servidor permite apagarlo (MFA_CAN_BE_DISABLED). */
    getMfaRequirement: async (): Promise<{ required: boolean; can_be_disabled: boolean }> =>
        (await client.get<{ required: boolean; can_be_disabled: boolean }>('/gov/security/mfa')).data,

    setMfaRequirement: async (required: boolean): Promise<boolean> => {
        const response = await client.post<{ required: boolean }>('/gov/security/mfa', { required });
        return response.data.required;
    },

    /** Alta disponibilidad: copias de la API y del frontend, y estado de cada contenedor (lo escribe el agente). */
    getHighAvailability: async (): Promise<HighAvailabilityState> =>
        (await client.get<HighAvailabilityState>('/gov/ha')).data,

    /** Cambia el número de copias; pide de nuevo la contraseña del administrador del sistema. */
    setHighAvailability: async (copies: number, password: string): Promise<HighAvailabilityState> =>
        (await client.post<HighAvailabilityState>('/gov/ha', { copies, password })).data,

    /**
     * Actualiza la configuración del sistema (requiere rol SUPER_ADMIN)
     */
    updateConfig: async (config: Partial<SystemConfig>): Promise<SystemConfig> => {
        const response = await client.put<SystemConfig>('/gov/config', config);
        return response.data;
    }
};

export interface HighAvailabilityContainer {
    name: string; state: string; detail: string; healthy: boolean;
    /** Arrancando: aún no pasa su primera revisión de salud. */
    starting?: boolean;
    usage?: { cpu_percent: number; memory_bytes: number; memory_limit_bytes: number } | null;
}

export interface HighAvailabilityService {
    service: string;
    /** Sigue el número de copias elegido (API y frontend); los demás son uno solo. */
    scaled: boolean;
    expected: number;
    healthy: number;
    containers: HighAvailabilityContainer[];
}

export interface HighAvailabilityState {
    agent: { alive: boolean; last_seen: number | null };
    host: { cpus: number | null; memory_bytes: number | null; max_copies: number; engine: string | null; client_ip_visible: boolean | null; cpu_used_percent?: number | null; memory_used_bytes?: number | null };
    copies: number;
    limits: { min: number; max: number };
    /** El agente todavía no aplicó la última elección. */
    pending: boolean;
    applied: { ok: boolean; copies: number; at: number; message: string | null; current: boolean } | null;
    services: HighAvailabilityService[];
}
