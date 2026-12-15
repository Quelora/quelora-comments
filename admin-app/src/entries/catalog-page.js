/**
 * Sets the component catalog's page before the app starts (imported first by `admin-catalog.jsx`).
 *
 * SPDX-License-Identifier: MIT
 */
import { lazy } from 'react';
import { setCatalogPage } from '../app/catalog';

setCatalogPage(
	lazy(
		() =>
			import(
				/* webpackChunkName: "kitchen-sink" */ '../pages/KitchenSinkPage'
			)
	)
);
