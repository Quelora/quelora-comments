/**
 * The date-fns locale of the interface language, given by AppProviders to the date pickers' provider
 * (./DatesProvider.jsx). Undefined for English: the pickers' adapter defaults to `en-US`.
 *
 * Kept apart from DatesProvider so the app's first download carries no date code: the pickers, their adapter and
 * date-fns come with the screens that show a date picker.
 *
 * SPDX-License-Identifier: MIT
 */
import { createContext } from 'react';

export const DateLocaleContext = createContext( undefined );
