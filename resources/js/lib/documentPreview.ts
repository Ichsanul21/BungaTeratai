export const OFFICE_MIMES = [
    'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
    'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
    'application/vnd.openxmlformats-officedocument.presentationml.presentation',
];

export type PreviewKind = 'pdf' | 'image' | 'office' | 'none';

/** Tentukan MIME dari ekstensi path bila metadata versi tidak tersedia. */
export const mimeDariPath = (path?: string | null): string | null => {
    if (!path) return null;
    const ext = path.split('.').pop()?.toLowerCase();
    if (ext === 'pdf') return 'application/pdf';
    if (ext === 'jpg' || ext === 'jpeg') return 'image/jpeg';
    if (ext === 'png') return 'image/png';
    if (ext === 'docx') return 'application/vnd.openxmlformats-officedocument.wordprocessingml.document';
    if (ext === 'xlsx') return 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';
    if (ext === 'pptx') return 'application/vnd.openxmlformats-officedocument.presentationml.presentation';
    if (ext === 'doc') return 'application/msword';
    if (ext === 'xls') return 'application/vnd.ms-excel';
    if (ext === 'ppt') return 'application/vnd.ms-powerpoint';
    return null;
};

export const formatFileSize = (bytes?: number | null): string => {
    if (bytes == null || Number.isNaN(Number(bytes))) return 'Tidak tersedia';
    const value = Number(bytes);
    if (value >= 1048576) return `${(value / 1048576).toFixed(2).replace('.', ',')} MB`;
    if (value >= 1024) return `${(value / 1024).toFixed(1).replace('.', ',')} KB`;
    return `${value} B`;
};

export const fileTypeLabel = (mime?: string | null, ext?: string | null): string => {
    const e = (ext ?? '').toLowerCase();
    if (e === 'pdf' || mime === 'application/pdf') return 'Dokumen PDF';
    if (['jpg', 'jpeg', 'png'].includes(e) || (mime ?? '').startsWith('image/')) return 'Gambar';
    if (e === 'docx' || e === 'doc') return 'Dokumen Word';
    if (e === 'xlsx' || e === 'xls') return 'Spreadsheet Excel';
    if (e === 'pptx' || e === 'ppt') return 'Presentasi PowerPoint';
    return e ? `Berkas ${e.toUpperCase()}` : 'Tidak diketahui';
};

export const resolvePreviewKind = (
    previewKind?: string | null,
    mime?: string | null,
    ext?: string | null,
): PreviewKind => {
    if (previewKind === 'pdf' || previewKind === 'image' || previewKind === 'office' || previewKind === 'none') {
        return previewKind;
    }
    if (mime === 'application/pdf' || ext === 'pdf') return 'pdf';
    if (['image/jpeg', 'image/png'].includes(mime ?? '') || ['jpg', 'jpeg', 'png'].includes(ext ?? '')) return 'image';
    if (OFFICE_MIMES.includes(mime ?? '') || ['docx', 'xlsx', 'pptx'].includes(ext ?? '')) return 'office';
    return 'none';
};
