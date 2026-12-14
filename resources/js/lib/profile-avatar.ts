/** Native, local-file-only preprocessing; authoritative limits are enforced again by PHP. */
export const avatarPolicy = {
    sourceBytes: 8 * 1024 * 1024,
    sourcePixels: 16_000_000,
    sourceDimension: 8192,
    uploadBytes: 524288,
    edge: 256,
} as const;
export type AvatarCrop = { zoom: number; x: number; y: number };
export type AvatarSource = {
    url: string;
    image: HTMLImageElement;
    width: number;
    height: number;
};
const invalid = () => new Error('profile_avatar_image_invalid');
const ascii = (bytes: Uint8Array, start: number, count: number) =>
    String.fromCharCode(...bytes.slice(start, start + count));
function bounded(width: number, height: number) {
    if (
        !Number.isInteger(width) ||
        !Number.isInteger(height) ||
        width < 1 ||
        height < 1 ||
        width > avatarPolicy.sourceDimension ||
        height > avatarPolicy.sourceDimension ||
        width * height > avatarPolicy.sourcePixels
    )
        throw invalid();
    return { width, height };
}
/** Inspect bounded raster headers BEFORE handing a file to the browser decoder. Not a decoder or trust boundary. */
export function avatarDimensions(buffer: ArrayBuffer) {
    if (buffer.byteLength < 24 || buffer.byteLength > avatarPolicy.sourceBytes)
        throw invalid();
    const b = new Uint8Array(buffer),
        v = new DataView(buffer);
    if (ascii(b, 0, 8) === '\x89PNG\r\n\x1a\n') {
        if (
            b.length < 33 ||
            v.getUint32(8) !== 13 ||
            ascii(b, 12, 4) !== 'IHDR'
        )
            throw invalid();
        let at = 8,
            chunks = 0;
        while (at + 12 <= b.length) {
            if (++chunks > 1024) throw invalid();
            const length = v.getUint32(at),
                kind = ascii(b, at + 4, 4);
            if (length > b.length - at - 12 || kind === 'acTL') throw invalid();
            at += length + 12;
            if (kind === 'IEND') break;
        }
        return bounded(v.getUint32(16), v.getUint32(20));
    }
    if (ascii(b, 0, 4) === 'RIFF' && ascii(b, 8, 4) === 'WEBP') {
        const kind = ascii(b, 12, 4);
        if (v.getUint32(4, true) + 8 !== b.length) throw invalid();
        if (kind === 'VP8X' && b.length >= 30) {
            if ((b[20] & 2) !== 0) throw invalid(); // No animation in a profile picture.
            return bounded(
                1 + b[24] + (b[25] << 8) + (b[26] << 16),
                1 + b[27] + (b[28] << 8) + (b[29] << 16),
            );
        }
        if (
            kind === 'VP8 ' &&
            b.length >= 30 &&
            b[23] === 0x9d &&
            b[24] === 1 &&
            b[25] === 0x2a
        )
            return bounded(
                v.getUint16(26, true) & 0x3fff,
                v.getUint16(28, true) & 0x3fff,
            );
        if (kind === 'VP8L' && b.length >= 25 && b[20] === 0x2f)
            return bounded(
                1 + b[21] + ((b[22] & 0x3f) << 8),
                1 + (b[22] >> 6) + (b[23] << 2) + ((b[24] & 0xf) << 10),
            );
        throw invalid();
    }
    if (b[0] === 0xff && b[1] === 0xd8) {
        let at = 2,
            markers = 0;
        while (at + 4 <= b.length) {
            if (++markers > 1024) throw invalid();
            if (b[at++] !== 0xff) throw invalid();
            while (at < b.length && b[at] === 0xff) at++;
            const marker = b[at++];
            if (marker === 0xda || marker === 0xd9) throw invalid();
            if (marker === 1 || (marker >= 0xd0 && marker <= 0xd8)) continue;
            if (at + 2 > b.length) throw invalid();
            const length = v.getUint16(at);
            if (length < 2 || at + length > b.length) throw invalid();
            if (
                [
                    0xc0, 0xc1, 0xc2, 0xc3, 0xc5, 0xc6, 0xc7, 0xc9, 0xca, 0xcb,
                    0xcd, 0xce, 0xcf,
                ].includes(marker)
            ) {
                if (length < 8) throw invalid();
                return bounded(v.getUint16(at + 5), v.getUint16(at + 3));
            }
            at += length;
        }
    }
    throw invalid();
}
export function avatarSquare(width: number, height: number, crop: AvatarCrop) {
    bounded(width, height);
    if (
        ![crop.zoom, crop.x, crop.y].every(Number.isFinite) ||
        crop.zoom < 1 ||
        crop.zoom > 3 ||
        crop.x < -1 ||
        crop.x > 1 ||
        crop.y < -1 ||
        crop.y > 1
    )
        throw invalid();
    const side = Math.min(width, height) / crop.zoom;
    return {
        side,
        x: ((width - side) * (crop.x + 1)) / 2,
        y: ((height - side) * (crop.y + 1)) / 2,
    };
}
export async function loadAvatarSource(file: File): Promise<AvatarSource> {
    if (file.size < 1 || file.size > avatarPolicy.sourceBytes) throw invalid();
    avatarDimensions(await file.arrayBuffer());
    const url = URL.createObjectURL(file),
        image = new Image();
    image.src = url;
    try {
        await image.decode();
        bounded(image.naturalWidth, image.naturalHeight);
        return {
            url,
            image,
            width: image.naturalWidth,
            height: image.naturalHeight,
        };
    } catch {
        URL.revokeObjectURL(url);
        throw invalid();
    }
}
export function releaseAvatarSource(source: AvatarSource) {
    source.image.src = '';
    URL.revokeObjectURL(source.url);
}
export async function encodeAvatar(
    source: AvatarSource,
    crop: AvatarCrop,
): Promise<File> {
    const square = avatarSquare(source.width, source.height, crop);
    const canvas = document.createElement('canvas');
    canvas.width = avatarPolicy.edge;
    canvas.height = avatarPolicy.edge;
    const context = canvas.getContext('2d');
    if (!context) throw invalid();
    context.drawImage(
        source.image,
        square.x,
        square.y,
        square.side,
        square.side,
        0,
        0,
        avatarPolicy.edge,
        avatarPolicy.edge,
    );
    const blob = await new Promise<Blob | null>((resolve) =>
        canvas.toBlob(resolve, 'image/webp', 0.82),
    );
    if (
        !blob ||
        blob.size < 1 ||
        blob.size > avatarPolicy.uploadBytes ||
        !['image/webp', 'image/png'].includes(blob.type)
    )
        throw invalid();
    return new File(
        [blob],
        blob.type === 'image/webp' ? 'avatar.webp' : 'avatar.png',
        { type: blob.type },
    );
}
