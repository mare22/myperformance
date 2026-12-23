/**
 * A picture made ready for the network, on the device, before it is sent.
 *
 * A phone's photo is 3-12 MB and 12-48 MP; what a meal photo is for - the portion on the plate, or
 * the eight figures of a nutrition label in 8 pt type - is plain at 2048 px on the long side. So:
 *  - decode it with its EXIF orientation applied (`createImageBitmap(..., {imageOrientation:
 *    'from-image'})`, an <img> where that is missing: both draw a portrait photo upright);
 *  - draw it once onto a canvas at most MAX_EDGE on the long side (about 3 MP: well under the
 *    canvas area iOS Safari silently blanks above);
 *  - encode JPEG at 0.85, stepping the quality down (then the size) until it is under TARGET_BYTES.
 * Re-encoding is also what makes an iPhone's HEIC a JPEG (Safari decodes HEIC natively) and what
 * drops the EXIF block - GPS included: a meal photographed at home must not carry home.
 * A file the browser cannot decode (HEIC on a desktop that cannot read it, a PDF) is a PhotoError
 * with code `decode`; nothing is ever sent as it is.
 */

const MAX_EDGE = 2048
/** what one picture may weigh after encoding (the API takes 10 MB; this keeps mobile data sane) */
const TARGET_BYTES = 1_500_000
const QUALITIES = [0.85, 0.75, 0.65]
/** the long side tried next when the lowest quality is still over the target */
const SMALLER_EDGES = [1600, 1280]

export type PhotoErrorCode = 'decode' | 'encode'

export class PhotoError extends Error {
  readonly code: PhotoErrorCode
  constructor(code: PhotoErrorCode) {
    super(code)
    this.code = code
    this.name = 'PhotoError'
  }
}

export interface PreparedPhoto {
  blob: Blob
  width: number
  height: number
}

type Source = ImageBitmap | HTMLImageElement

async function decode(file: Blob): Promise<Source> {
  if (typeof createImageBitmap === 'function') {
    try {
      return await createImageBitmap(file, { imageOrientation: 'from-image' })
    } catch {
      // an older Safari without the options, or a format only <img> knows: try that
    }
  }
  const url = URL.createObjectURL(file)
  try {
    return await new Promise<HTMLImageElement>((resolve, reject) => {
      const img = new Image()
      img.decoding = 'async'
      img.onload = () => resolve(img)
      img.onerror = () => reject(new PhotoError('decode'))
      img.src = url
    })
  } finally {
    // revoked on the next tick, so a decode still in flight finishes
    setTimeout(() => URL.revokeObjectURL(url), 0)
  }
}

function size(source: Source): { w: number; h: number } {
  return 'naturalWidth' in source ? { w: source.naturalWidth, h: source.naturalHeight } : { w: source.width, h: source.height }
}

function draw(source: CanvasImageSource, w: number, h: number, edge: number): HTMLCanvasElement {
  const scale = Math.min(1, edge / Math.max(w, h))
  const canvas = document.createElement('canvas')
  canvas.width = Math.max(1, Math.round(w * scale))
  canvas.height = Math.max(1, Math.round(h * scale))
  const ctx = canvas.getContext('2d')
  if (!ctx) throw new PhotoError('encode')
  ctx.imageSmoothingQuality = 'high'
  ctx.drawImage(source, 0, 0, canvas.width, canvas.height)
  return canvas
}

function encode(canvas: HTMLCanvasElement, quality: number): Promise<Blob> {
  return new Promise((resolve, reject) => {
    canvas.toBlob((blob) => (blob && blob.size > 0 ? resolve(blob) : reject(new PhotoError('encode'))), 'image/jpeg', quality)
  })
}

/** The picture as a JPEG of at most MAX_EDGE px on its long side, upright, without its metadata. */
export async function preparePhoto(file: Blob): Promise<PreparedPhoto> {
  let source: Source
  try {
    source = await decode(file)
  } catch {
    throw new PhotoError('decode')
  }
  const { w, h } = size(source)
  if (!w || !h) throw new PhotoError('decode')
  let canvas: HTMLCanvasElement
  try {
    canvas = draw(source, w, h, MAX_EDGE)
  } finally {
    if ('close' in source) source.close()
  }
  let blob: Blob | null = null
  for (const q of QUALITIES) {
    blob = await encode(canvas, q)
    if (blob.size <= TARGET_BYTES) return { blob, width: canvas.width, height: canvas.height }
  }
  // still heavy (a busy, noisy picture): fewer pixels at the lowest quality
  for (const edge of SMALLER_EDGES) {
    if (Math.max(canvas.width, canvas.height) <= edge) continue
    const smaller = draw(canvas, canvas.width, canvas.height, edge)
    blob = await encode(smaller, QUALITIES[QUALITIES.length - 1]!)
    if (blob.size <= TARGET_BYTES) return { blob, width: smaller.width, height: smaller.height }
    canvas = smaller
  }
  return { blob: blob!, width: canvas.width, height: canvas.height }
}
