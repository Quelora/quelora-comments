/**
 * Registers loader.mjs for the admin app's unit tests (`node --import`).
 */
import { register } from 'node:module';

register( './loader.mjs', import.meta.url );
