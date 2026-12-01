import client from '../../api/axios';
import { saveBlob } from '../../api/downloadCsv';

export interface Adjunto {
  ADJ_Adjunto: string;
  ADJ_Nombre_Original: string;
  ADJ_Tipo_MIME?: string | null;
  ADJ_Tamano_Bytes: number;
  ADJ_Categoria: string;
  ADJ_Descripcion?: string | null;
  ADJ_Fecha_Subida: string;
  ACT_Activo?: string | null;
  /** Evento del kardex cuando el archivo es la evidencia de un movimiento. */
  KDX_Evento?: number | null;
  USU_Usuario?: string | null;
}

/** A qué pertenecen los archivos: un activo (su ficha) o un evento del kardex (las evidencias del movimiento). */
export type AttachmentOwner = { kind: 'activos'; id: string } | { kind: 'eventos'; id: number };

const ruta = (owner: AttachmentOwner) => `/adjuntos/${owner.kind}/${owner.id}`;

export const attachmentService = {
  list: async (owner: AttachmentOwner): Promise<Adjunto[]> => (await client.get<Adjunto[]>(ruta(owner))).data,

  upload: async (owner: AttachmentOwner, file: File, categoria: string, descripcion?: string): Promise<Adjunto> => {
    const form = new FormData();
    form.append('file', file);
    form.append('categoria', categoria);
    if (descripcion) form.append('descripcion', descripcion);
    // El cliente axios NO fija Content-Type global, así el navegador pone
    // `multipart/form-data` con boundary automáticamente para el FormData.
    return (await client.post<Adjunto>(ruta(owner), form)).data;
  },

  // Descarga autenticada: pedimos el blob (el interceptor de axios inyecta el
  // token) y disparamos la descarga en el navegador.
  download: async (adj: Adjunto): Promise<void> => {
    const r = await client.get(`/adjuntos/${adj.ADJ_Adjunto}/download`, { responseType: 'blob' });
    saveBlob(r.data as Blob, adj.ADJ_Nombre_Original);
  },

  /** El archivo tal cual (con su tipo), para verlo sin descargarlo. */
  blob: async (id: string): Promise<Blob> => (await client.get<Blob>(`/adjuntos/${id}/download`, { responseType: 'blob' })).data,

  /** Dirección local (blob:) del archivo, para mostrar una foto; quien la pide la libera con URL.revokeObjectURL. */
  objectUrl: async (id: string): Promise<string> => {
    const r = await client.get(`/adjuntos/${id}/download`, { responseType: 'blob' });
    return URL.createObjectURL(r.data as Blob);
  },

  remove: async (id: string): Promise<void> => {
    await client.delete(`/adjuntos/${id}`);
  },
};
