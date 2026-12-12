import { useState } from 'react'
import { AlertCircle, ChevronDown, ChevronUp, Eye, FileText, Hash, Loader2, MapPin, X } from 'lucide-react'
import { api } from '../../lib/api'
import { useToast } from '../ui/Toast'

function InstagramIcon({ className = 'h-5 w-5' }: { className?: string }) {
  return (
    <svg className={className} viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round">
      <rect width="20" height="20" x="2" y="2" rx="5" ry="5" />
      <path d="M16 11.37A4 4 0 1 1 12.63 8 4 4 0 0 1 16 11.37z" />
      <line x1="17.5" x2="17.51" y1="6.5" y2="6.5" />
    </svg>
  )
}

export type InstagramImportResult = {
  title: string
  slug: string
  excerpt: string
  body: string
  cover_path: string
  cover_url: string
  category_id?: string | null
  category_name?: string | null
  tags_text: string
  focus_keyword: string
  meta_title: string
  meta_description: string
  images_count: number
  source_url: string
  author?: string | null
  scraper_tier?: string | null
  metadata?: {
    media_type?: string
    location?: string | null
    hashtags?: string[]
    mentions?: string[]
    likes_count?: number | null
    comments_count?: number | null
  }
  sources?: Array<{ type?: string; title: string; url: string }>
  fact_check_notes?: string[]
}

type InstagramPreviewData = {
  shortcode: string
  media_type?: 'image' | 'carousel' | 'video'
  caption: string
  author?: string | null
  author_full_name?: string | null
  taken_at?: string | null
  location?: string | null
  hashtags?: string[]
  likes_count?: number | null
  comments_count?: number | null
  images: string[]
  scraper_tier?: string
}

const TIER_LABELS: Record<string, string> = {
  native_direct: 'Tier 1: Native SSR',
  embed_captioned: 'Tier 2: Embed Publik',
  native_web_api: 'Tier 3: Web API / GraphQL',
  rapidapi: 'Tier 4: RapidAPI',
  oembed: 'Tier 5: Meta oEmbed',
}

function isSupportedInstagramInput(rawUrl: string): boolean {
  try {
    const parsed = new URL(rawUrl)
    const host = parsed.hostname.toLowerCase()
    return ['instagram.com', 'www.instagram.com', 'm.instagram.com', 'instagr.am', 'www.instagr.am'].includes(host)
  } catch {
    return false
  }
}

interface Props {
  isOpen: boolean
  onClose: () => void
  onSuccess: (data: InstagramImportResult) => void
}

export function InstagramImportModal({ isOpen, onClose, onSuccess }: Props) {
  const toast = useToast()
  const [url, setUrl] = useState('')
  const [tone, setTone] = useState<'formal_news' | 'achievement' | 'casual'>('formal_news')
  const [showManualCaption, setShowManualCaption] = useState(false)
  const [manualCaption, setManualCaption] = useState('')
  const [loading, setLoading] = useState(false)
  const [previewLoading, setPreviewLoading] = useState(false)
  const [preview, setPreview] = useState<InstagramPreviewData | null>(null)
  const [errorMsg, setErrorMsg] = useState('')

  if (!isOpen) return null

  const handlePreview = async () => {
    const cleanUrl = url.trim()
    if (!cleanUrl || !isSupportedInstagramInput(cleanUrl)) {
      setErrorMsg('Masukkan tautan instagram.com atau instagr.am yang valid terlebih dahulu.')
      return
    }

    setErrorMsg('')
    setPreviewLoading(true)
    try {
      const res = await api.post<{ success: boolean; data: InstagramPreviewData }>(
        '/admin/articles/preview-instagram',
        { url: cleanUrl }
      )
      if (res.data?.success && res.data?.data) {
        setPreview(res.data.data)
        if (res.data.data.caption && !manualCaption.trim()) {
          setManualCaption(res.data.data.caption)
        }
      }
    } catch (err: any) {
      const msg =
        err.response?.data?.message ||
        err.message ||
        'Gagal mengambil pratinjau postingan Instagram.'
      setErrorMsg(msg)
    } finally {
      setPreviewLoading(false)
    }
  }

  const handleGenerate = async (e: React.FormEvent) => {
    e.preventDefault()
    const cleanUrl = url.trim()
    if (!cleanUrl) {
      setErrorMsg('Masukkan tautan postingan Instagram terlebih dahulu.')
      return
    }

    if (!isSupportedInstagramInput(cleanUrl)) {
      setErrorMsg('Tautan harus berasal dari instagram.com atau instagr.am (contoh: https://www.instagram.com/p/...).')
      return
    }

    setErrorMsg('')
    setLoading(true)

    try {
      const res = await api.post<{ success: boolean; data: InstagramImportResult }>(
        '/admin/articles/generate-from-instagram',
        {
          url: cleanUrl,
          tone,
          manual_caption: manualCaption.trim() || undefined,
        }
      )

      if (res.data?.success && res.data?.data) {
        toast.success(
          `Artikel berhasil dibuat. ${res.data.data.images_count} foto ditata ke galeri.`
        )
        onSuccess(res.data.data)
        onClose()
      } else {
        throw new Error('Respon tidak valid dari server.')
      }
    } catch (err: any) {
      const msg =
        err.response?.data?.message ||
        err.message ||
        'Terjadi kesalahan saat memproses link Instagram.'
      setErrorMsg(msg)
      toast.error(msg)
    } finally {
      setLoading(false)
    }
  }

  return (
    <div
      className="fixed inset-0 z-50 flex items-center justify-center p-4 bg-slate-950/60 backdrop-blur-xs"
      role="dialog"
      aria-modal="true"
      aria-labelledby="instagram-import-title"
    >
      <div className="relative w-full max-w-xl max-h-[92vh] overflow-y-auto rounded-2xl border border-slate-200 bg-white shadow-2xl dark:border-slate-800 dark:bg-slate-900">
        {/* Header */}
        <div className="flex items-start justify-between p-5 pb-3">
          <div className="flex items-center gap-3">
            <div className="flex h-10 w-10 items-center justify-center rounded-xl bg-pink-500/10 text-pink-600 dark:bg-pink-900/30 dark:text-pink-300">
              <InstagramIcon className="h-5 w-5" />
            </div>
            <div>
              <h3 id="instagram-import-title" className="text-base font-bold text-slate-900 dark:text-white">
                Import dari Instagram
              </h3>
              <p className="text-xs text-slate-500 dark:text-slate-400">
                Ubah postingan, carousel, reels, atau tautan share menjadi draf berita sekolah.
              </p>
            </div>
          </div>
          <button
            type="button"
            aria-label="Tutup modal"
            disabled={loading || previewLoading}
            onClick={onClose}
            className="flex min-h-[44px] min-w-[44px] items-center justify-center rounded-lg text-slate-400 hover:bg-slate-100 hover:text-slate-600 dark:hover:bg-slate-800 dark:hover:text-slate-300"
          >
            <X className="h-5 w-5" />
          </button>
        </div>

        {/* Form Body */}
        <form onSubmit={handleGenerate} className="p-5 pt-2 space-y-4">
          {errorMsg && (
            <div className="flex items-start gap-2.5 rounded-xl border border-rose-200 bg-rose-50/80 p-3 text-xs text-rose-800 dark:border-rose-900/50 dark:bg-rose-950/40 dark:text-rose-300">
              <AlertCircle className="h-4 w-4 shrink-0 mt-0.5" />
              <span>{errorMsg}</span>
            </div>
          )}

          <div>
            <label htmlFor="ig-url-input" className="block text-xs font-semibold uppercase tracking-wider text-slate-600 dark:text-slate-400 mb-1.5">
              Tautan Postingan / Reels / Share Instagram
            </label>
            <div className="flex flex-col sm:flex-row gap-2">
              <input
                id="ig-url-input"
                type="url"
                placeholder="https://www.instagram.com/p/... atau /share/p/..."
                value={url}
                onChange={(e) => {
                  setUrl(e.target.value)
                  if (preview) setPreview(null)
                }}
                disabled={loading || previewLoading}
                autoFocus
                required
                className="min-h-[44px] flex-1 rounded-xl border border-slate-300 bg-slate-50 px-3.5 py-2.5 text-sm text-slate-900 outline-none transition focus:border-pink-500 focus:bg-white dark:border-slate-700 dark:bg-slate-800/80 dark:text-white dark:focus:border-pink-500"
              />
              <button
                type="button"
                disabled={loading || previewLoading || !url.trim()}
                onClick={handlePreview}
                className="inline-flex min-h-[44px] items-center justify-center gap-1.5 rounded-xl border border-slate-300 bg-white px-4 py-2 text-xs font-semibold text-slate-700 transition hover:bg-slate-50 disabled:cursor-not-allowed disabled:opacity-50 dark:border-slate-700 dark:bg-slate-800 dark:text-slate-200 dark:hover:bg-slate-700"
              >
                {previewLoading ? (
                  <>
                    <Loader2 className="h-4 w-4 animate-spin" />
                    Memuat…
                  </>
                ) : (
                  <>
                    <Eye className="h-4 w-4" />
                    Pratinjau
                  </>
                )}
              </button>
            </div>
            <p className="mt-1 text-[11px] text-slate-500 dark:text-slate-400">
              Mendukung foto tunggal, carousel multi-foto, reels, dan tautan pendek instagr.am.
            </p>
          </div>

          {/* Preview Card */}
          {preview && (
            <div className="rounded-xl border border-slate-200 bg-slate-50/70 p-3.5 space-y-2.5 dark:border-slate-800 dark:bg-slate-800/40">
              <div className="flex flex-wrap items-center justify-between gap-2 text-xs">
                <div className="flex items-center gap-2 font-semibold text-slate-800 dark:text-slate-200">
                  <span>{preview.author ? `@${preview.author}` : `Kode ${preview.shortcode}`}</span>
                  {preview.media_type && (
                    <span className="rounded-md bg-slate-200/80 px-2 py-0.5 text-[10px] uppercase tracking-wide text-slate-700 dark:bg-slate-700 dark:text-slate-200">
                      {preview.media_type} ({preview.images.length} media)
                    </span>
                  )}
                </div>
                {preview.scraper_tier && (
                  <span className="rounded-md bg-emerald-100 px-2 py-0.5 text-[10px] font-medium text-emerald-800 dark:bg-emerald-950/60 dark:text-emerald-300">
                    {TIER_LABELS[preview.scraper_tier] || preview.scraper_tier}
                  </span>
                )}
              </div>

              {preview.location && (
                <div className="flex items-center gap-1.5 text-[11px] text-slate-600 dark:text-slate-400">
                  <MapPin className="h-3.5 w-3.5 shrink-0" />
                  <span>{preview.location}</span>
                </div>
              )}

              {preview.caption && (
                <p className="line-clamp-3 text-xs text-slate-700 dark:text-slate-300 leading-relaxed">
                  {preview.caption}
                </p>
              )}

              {preview.hashtags && preview.hashtags.length > 0 && (
                <div className="flex flex-wrap items-center gap-1.5">
                  <Hash className="h-3 w-3 text-slate-400 shrink-0" />
                  {preview.hashtags.slice(0, 6).map((tag) => (
                    <span
                      key={tag}
                      className="rounded-md bg-white px-1.5 py-0.5 text-[10px] text-slate-600 border border-slate-200 dark:bg-slate-900 dark:border-slate-700 dark:text-slate-300"
                    >
                      #{tag}
                    </span>
                  ))}
                </div>
              )}

              {preview.images.length > 0 && (
                <div className="grid grid-cols-4 gap-2 pt-1">
                  {preview.images.slice(0, 4).map((imgUrl, index) => (
                    <img
                      key={imgUrl}
                      src={imgUrl}
                      alt={`Pratinjau media ${index + 1}`}
                      className="h-16 w-full rounded-lg object-cover border border-slate-200 dark:border-slate-700"
                      loading="lazy"
                    />
                  ))}
                </div>
              )}
            </div>
          )}

          <div>
            <label className="block text-xs font-semibold uppercase tracking-wider text-slate-600 dark:text-slate-400 mb-1.5">
              Gaya Penulisan Artikel
            </label>
            <div className="grid grid-cols-3 gap-2">
              {[
                { id: 'formal_news', label: 'Berita Formal', desc: 'Resmi & Edukatif' },
                { id: 'achievement', label: 'Rilis Prestasi', desc: 'Apresiasi Siswa' },
                { id: 'casual', label: 'Liputan Ekskul', desc: 'Hangat & Aktif' },
              ].map((opt) => (
                <button
                  key={opt.id}
                  type="button"
                  disabled={loading}
                  onClick={() => setTone(opt.id as any)}
                  className={`flex min-h-[44px] flex-col items-center justify-center p-2.5 rounded-xl border text-center transition ${
                    tone === opt.id
                      ? 'border-pink-500 bg-pink-50/50 text-pink-700 font-semibold dark:bg-pink-950/30 dark:border-pink-500 dark:text-pink-300'
                      : 'border-slate-200 bg-white text-slate-600 hover:border-slate-300 dark:border-slate-800 dark:bg-slate-850 dark:text-slate-400'
                  }`}
                >
                  <span className="text-xs">{opt.label}</span>
                  <span className="text-[10px] opacity-75">{opt.desc}</span>
                </button>
              ))}
            </div>
          </div>

          {/* Collapsible Manual Caption */}
          <div className="rounded-xl border border-slate-200 bg-slate-50/50 dark:border-slate-800 dark:bg-slate-850/50">
            <button
              type="button"
              onClick={() => setShowManualCaption(!showManualCaption)}
              className="flex min-h-[44px] w-full items-center justify-between px-3 py-2 text-left text-xs font-medium text-slate-600 dark:text-slate-400 hover:text-slate-900 dark:hover:text-white"
            >
              <span>Opsi Tambahan: Tempel atau Ubah Caption Manual</span>
              {showManualCaption ? <ChevronUp className="h-4 w-4" /> : <ChevronDown className="h-4 w-4" />}
            </button>
            {showManualCaption && (
              <div className="p-3 pt-0 border-t border-slate-200/60 dark:border-slate-800/60">
                <textarea
                  rows={3}
                  placeholder="Tempelkan caption asli dari Instagram di sini jika akun diprivate atau scraper terkendala..."
                  value={manualCaption}
                  onChange={(e) => setManualCaption(e.target.value)}
                  disabled={loading}
                  className="mt-2 w-full rounded-lg border border-slate-300 bg-white p-2.5 text-xs text-slate-900 outline-none focus:border-pink-500 dark:border-slate-700 dark:bg-slate-800 dark:text-white"
                />
              </div>
            )}
          </div>

          {/* Loading Status */}
          {loading && (
            <div className="flex items-center gap-3 rounded-xl border border-pink-100 bg-pink-50/60 p-3.5 dark:border-pink-900/30 dark:bg-pink-950/20">
              <Loader2 className="h-5 w-5 animate-spin text-pink-600 dark:text-pink-400 shrink-0" />
              <p className="text-xs font-semibold text-slate-800 dark:text-slate-200">
                Sedang mengambil konten postingan dan menyusun draf berita…
              </p>
            </div>
          )}

          {/* Actions */}
          <div className="flex items-center justify-end gap-2.5 pt-2">
            <button
              type="button"
              disabled={loading || previewLoading}
              onClick={onClose}
              className="min-h-[44px] rounded-xl px-4 py-2 text-xs font-semibold text-slate-600 hover:bg-slate-100 dark:text-slate-300 dark:hover:bg-slate-800"
            >
              Batal
            </button>
            <button
              type="submit"
              disabled={loading || previewLoading || !url.trim()}
              className="inline-flex min-h-[44px] items-center gap-2 rounded-xl bg-pink-600 px-5 py-2 text-xs font-semibold text-white shadow-md transition hover:bg-pink-700 active:scale-[0.98] disabled:cursor-not-allowed disabled:opacity-50"
            >
              {loading ? (
                <>
                  <Loader2 className="h-4 w-4 animate-spin" />
                  Memproses…
                </>
              ) : (
                <>
                  <FileText className="h-4 w-4" />
                  Import &amp; Susun Berita
                </>
              )}
            </button>
          </div>
        </form>
      </div>
    </div>
  )
}
