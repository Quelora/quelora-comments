/**
 * Gamification packs for the end-to-end tests (specs/gamification.md §7): a tar archive, gzip-compressed, with
 * `manifest.json` at its root and the images under `assets/`, built in memory; and small grayscale PNG images.
 */
import { crc32, deflateSync, gzipSync } from 'node:zlib';

/**
 * A tar header field: the text, NUL padded to its length.
 *
 * @param {Buffer} header The header.
 * @param {number} offset The field's offset.
 * @param {number} length Its length.
 * @param {string} text   Its text.
 */
function field( header, offset, length, text ) {
	header.write( text.slice( 0, length ), offset, 'utf8' );
}

/**
 * One entry: its ustar header and its content padded to 512 bytes.
 *
 * @param {string} name    The name.
 * @param {Buffer} content The content (empty for a link or a folder).
 * @param {string} [type]  The type flag: `0` a file, `5` a folder, `2` a symbolic link, `1` a hard link.
 * @param {string} [link]  A link's target.
 * @return {Buffer} The entry.
 */
function entry( name, content, type = '0', link = '' ) {
	const header = Buffer.alloc( 512 );
	field( header, 0, 100, name );
	field( header, 100, 8, '0000644' );
	field( header, 108, 8, '0000000' );
	field( header, 116, 8, '0000000' );
	field( header, 124, 12, content.length.toString( 8 ).padStart( 11, '0' ) );
	field( header, 136, 12, '14000000000' );
	header.fill( 0x20, 148, 156 );
	field( header, 156, 1, type );
	field( header, 157, 100, link );
	field( header, 257, 6, 'ustar' );
	field( header, 263, 2, '00' );
	let sum = 0;
	for ( const byte of header ) {
		sum += byte;
	}
	field( header, 148, 8, sum.toString( 8 ).padStart( 6, '0' ) + '\0 ' );
	const padding = ( 512 - ( content.length % 512 ) ) % 512;
	return Buffer.concat( [ header, content, Buffer.alloc( padding ) ] );
}

/**
 * A pack: the manifest, the images under `assets/`, and any other raw entries (a link, a file outside `assets/`).
 *
 * @param {Object}                                                                manifest The manifest.
 * @param {Object<string, Buffer>}                                                assets   Files by name under `assets/`.
 * @param {Array<{name: string, content?: Buffer, type?: string, link?: string}>} [extra]  More entries, as given.
 * @return {Buffer} The gzip-compressed archive.
 */
export function pack( manifest, assets, extra = [] ) {
	const entries = [
		entry( 'manifest.json', Buffer.from( JSON.stringify( manifest ) ) ),
		entry( 'assets/', Buffer.alloc( 0 ), '5' ),
	];
	for ( const [ name, content ] of Object.entries( assets ) ) {
		entries.push( entry( `assets/${ name }`, content ) );
	}
	for ( const { name, content, type, link } of extra ) {
		entries.push( entry( name, content ?? Buffer.alloc( 0 ), type, link ) );
	}
	entries.push( Buffer.alloc( 1024 ) );
	return gzipSync( Buffer.concat( entries ) );
}

/**
 * A PNG chunk with its length and CRC.
 *
 * @param {string} type The chunk type.
 * @param {Buffer} data Its data.
 * @return {Buffer} The chunk.
 */
function chunk( type, data ) {
	const length = Buffer.alloc( 4 );
	length.writeUInt32BE( data.length );
	const body = Buffer.concat( [ Buffer.from( type, 'latin1' ), data ] );
	const sum = Buffer.alloc( 4 );
	sum.writeUInt32BE( crc32( body ) );
	return Buffer.concat( [ length, body, sum ] );
}

/**
 * A grayscale PNG of one shade.
 *
 * @param {number} shade  The gray, 0–255 (different shades make different files).
 * @param {number} [size] Width and height.
 * @return {Buffer} The image.
 */
export function png( shade, size = 16 ) {
	const header = Buffer.alloc( 13 );
	header.writeUInt32BE( size, 0 );
	header.writeUInt32BE( size, 4 );
	header[ 8 ] = 8;
	header[ 9 ] = 0;
	const row = Buffer.concat( [
		Buffer.from( [ 0 ] ),
		Buffer.alloc( size, shade ),
	] );
	const pixels = Buffer.concat( Array.from( { length: size }, () => row ) );
	return Buffer.concat( [
		Buffer.from( [ 0x89, 0x50, 0x4e, 0x47, 0x0d, 0x0a, 0x1a, 0x0a ] ),
		chunk( 'IHDR', header ),
		chunk( 'IDAT', deflateSync( pixels ) ),
		chunk( 'IEND', Buffer.alloc( 0 ) ),
	] );
}

/**
 * A frame item of a manifest, its image `<file>` and thumbnail `thumbs/<file>`.
 *
 * @param {string} name    The item's name.
 * @param {string} file    The image's name under `assets/`.
 * @param {number} [price] Its price.
 * @return {Object} The item.
 */
export function frame( name, file, price = 10 ) {
	return {
		name,
		description: `${ name }, from a pack`,
		effectType: 'PROFILE_FRAME',
		type: 'PERMANENT',
		category: 'COSMETIC',
		priceCoins: price,
		assetFile: file,
		thumbFile: `thumbs/${ file }`,
		metadata: { shape: 'CIRCULAR' },
	};
}
