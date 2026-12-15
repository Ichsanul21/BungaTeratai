import Modal from '@/Components/Modal';
import { fileTypeLabel, formatFileSize, resolvePreviewKind } from '@/lib/documentPreview';
import { Button } from 'antd';
import { Download, FileWarning, RotateCcw, ZoomIn, ZoomOut } from 'lucide-react';
import { useEffect, useState } from 'react';

export type PreviewDocument = {
    id: number;
    document_name?: string;
    document_number?: string | null;
    category_name?: string | null;
    group_code?: string | null;
    owner_name?: string | null;
    issue_date?: string | null;
    source_type?: string | null;
    file_name?: string | null;
    file_mime?: string | null;
    file_extension?: string | null;
    file_size?: number | null;
    file_exists?: boolean;
    preview_kind?: string | null;
};

/**
 * Modal pratinjau dokumen yang dipakai bersama oleh Document Center,
 * Fleet Management, dan Voyage Management.
 */
export default function DocumentPreviewModal({
    show,
    document,
    onClose,
    previewSrc,
    canDownload: canDownloadProp,
    fallbackMessage,
}: {
    show: boolean;
    document: PreviewDocument | null;
    onClose: () => void;
    /** URL pratinjau khusus, misalnya object URL untuk berkas lokal sebelum upload. */
    previewSrc?: string | null;
    /** Paksa tampil/sembunyi tombol unduh (berkas lokal belum tersimpan). */
    canDownload?: boolean;
    /** Pesan fallback khusus bila format tidak dapat dipratinjau. */
    fallbackMessage?: string;
}) {
    const [zoom, setZoom] = useState(1);
    const [imageError, setImageError] = useState(false);

    useEffect(() => {
        setZoom(1);
        setImageError(false);
    }, [document?.id, previewSrc]);

    const kind = resolvePreviewKind(document?.preview_kind, document?.file_mime, document?.file_extension);
    const canDownload = canDownloadProp ?? (Boolean(document) && (Boolean(document?.file_exists) || document?.source_type === 'terbitan'));
    const previewUrl = previewSrc ?? (document ? `/dokumen/${document.id}/preview` : undefined);
    const downloadUrl = document ? `/dokumen/${document.id}/download` : undefined;

    return (
        <Modal
            show={show && Boolean(document)}
            onClose={onClose}
            maxWidth="4xl"
            title={document?.document_name ?? 'Pratinjau Dokumen'}
            eyebrow="Pratinjau Dokumen"
            description={
                document
                    ? [document.document_number, document.category_name, document.owner_name]
                          .filter(Boolean)
                          .join(' · ')
                    : undefined
            }
            footer={
                <>
                    <Button onClick={onClose}>Tutup</Button>
                    {canDownload && (
                        <a href={downloadUrl} target="_blank" rel="noreferrer">
                            <Button type="primary" icon={<Download size={15} />}>
                                Unduh Berkas
                            </Button>
                        </a>
                    )}
                </>
            }
        >
            {document && (
                <div className="space-y-4 p-4 sm:p-6" key={`${document.id}-${previewSrc ?? ''}`}>
                    <div className="grid grid-cols-2 gap-3 rounded-xl border border-[#E3E8F0] bg-[#F8FAFC] p-3 sm:grid-cols-3 lg:grid-cols-6">
                        <div className="min-w-0">
                            <p className="font-mono text-[9px] font-medium uppercase tracking-[0.12em] text-[#5B6474]">Nama Berkas</p>
                            <p className="mt-0.5 truncate text-xs font-medium text-[#111827]" title={document.file_name ?? undefined}>
                                {document.file_name ?? 'Belum ada berkas'}
                            </p>
                        </div>
                        <div className="min-w-0">
                            <p className="font-mono text-[9px] font-medium uppercase tracking-[0.12em] text-[#5B6474]">Tipe</p>
                            <p className="mt-0.5 truncate text-xs font-medium text-[#111827]">
                                {fileTypeLabel(document.file_mime, document.file_extension)}
                            </p>
                        </div>
                        <div className="min-w-0">
                            <p className="font-mono text-[9px] font-medium uppercase tracking-[0.12em] text-[#5B6474]">Ukuran</p>
                            <p className="mt-0.5 truncate text-xs font-medium text-[#111827]">{formatFileSize(document.file_size)}</p>
                        </div>
                        <div className="min-w-0">
                            <p className="font-mono text-[9px] font-medium uppercase tracking-[0.12em] text-[#5B6474]">Pemilik</p>
                            <p className="mt-0.5 truncate text-xs font-medium text-[#111827]" title={document.owner_name ?? undefined}>
                                {document.owner_name ?? 'Tidak tersedia'}
                            </p>
                        </div>
                        <div className="min-w-0">
                            <p className="font-mono text-[9px] font-medium uppercase tracking-[0.12em] text-[#5B6474]">Tanggal</p>
                            <p className="mt-0.5 truncate text-xs font-medium text-[#111827]">{document.issue_date ?? '-'}</p>
                        </div>
                        <div className="min-w-0">
                            <p className="font-mono text-[9px] font-medium uppercase tracking-[0.12em] text-[#5B6474]">Kategori</p>
                            <p className="mt-0.5 truncate text-xs font-medium text-[#111827]" title={document.category_name ?? undefined}>
                                {document.category_name ?? 'Tanpa kategori'}
                            </p>
                        </div>
                    </div>

                    {kind === 'pdf' ? (
                        <iframe
                            key={`pdf-${document.id}`}
                            src={previewUrl}
                            title={`Pratinjau ${document.document_name ?? 'dokumen'}`}
                            className="h-[62vh] min-h-[380px] w-full rounded-xl border border-[#E3E8F0] bg-[#F5F7FA]"
                        />
                    ) : kind === 'image' ? (
                        <div>
                            <div className="mb-2 flex items-center justify-end gap-1.5">
                                <Button
                                    size="small"
                                    icon={<ZoomOut size={14} />}
                                    onClick={() => setZoom((value) => Math.max(0.5, Math.round((value - 0.25) * 100) / 100))}
                                    aria-label="Perkecil gambar"
                                />
                                <Button
                                    size="small"
                                    icon={<ZoomIn size={14} />}
                                    onClick={() => setZoom((value) => Math.min(3, Math.round((value + 0.25) * 100) / 100))}
                                    aria-label="Perbesar gambar"
                                />
                                <Button size="small" icon={<RotateCcw size={14} />} onClick={() => setZoom(1)}>
                                    Reset
                                </Button>
                            </div>
                            <div className="max-h-[58vh] min-h-[260px] overflow-auto rounded-xl border border-[#E3E8F0] bg-[#F5F7FA] p-3">
                                {imageError ? (
                                    <div className="flex min-h-[240px] flex-col items-center justify-center gap-2 text-center">
                                        <FileWarning size={22} className="text-[#B45309]" />
                                        <p className="text-sm font-medium text-[#111827]">Gambar tidak dapat dimuat</p>
                                        <p className="max-w-sm text-xs text-[#5B6474]">Gunakan tombol unduh untuk membuka berkas asli.</p>
                                    </div>
                                ) : (
                                    <img
                                        key={`img-${document.id}`}
                                        src={previewUrl}
                                        alt={`Pratinjau ${document.document_name ?? 'dokumen'}`}
                                        onError={() => setImageError(true)}
                                        className="mx-auto block max-w-full origin-top transition-transform duration-200"
                                        style={{ transform: `scale(${zoom})` }}
                                    />
                                )}
                            </div>
                            <p className="mt-2 text-xs text-[#5B6474]">Gunakan tombol zoom untuk memperbesar gambar. Area pratinjau dapat digeser.</p>
                        </div>
                    ) : kind === 'office' ? (
                        <iframe
                            key={`office-${document.id}`}
                            src={previewUrl}
                            title={`Pratinjau ${document.document_name ?? 'dokumen'}`}
                            className="h-[62vh] min-h-[380px] w-full rounded-xl border border-[#E3E8F0] bg-[#F5F7FA]"
                        />
                    ) : (
                        <div className="flex flex-col items-center justify-center rounded-xl border border-dashed border-[#E3E8F0] bg-[#F5F7FA]/60 px-6 py-12 text-center">
                            <FileWarning size={24} className="text-[#B45309]" />
                            <p className="mt-3 text-sm font-semibold text-[#111827]">Pratinjau tidak tersedia</p>
                            <p className="mt-1 max-w-md text-xs leading-relaxed text-[#5B6474]">
                                {fallbackMessage ?? (document.file_exists || document.source_type === 'terbitan'
                                    ? 'Format berkas ini belum dapat ditampilkan langsung. Unduh berkas untuk membukanya.'
                                    : 'Dokumen ini belum memiliki berkas fisik. Unggah versi baru melalui Document Center untuk melampirkan berkas.')}
                            </p>
                        </div>
                    )}
                </div>
            )}
        </Modal>
    );
}
