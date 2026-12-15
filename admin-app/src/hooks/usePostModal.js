/**
 * Whether the post form's dialog is open and for which post: `edit` for a post with an entity, `create` otherwise.
 * Ported from quelora-dashboard (src/hooks/usePostModal.js), unchanged.
 *
 * SPDX-License-Identifier: MIT
 */
import { useState } from 'react';

/**
 * @return {{isOpen: boolean, currentPost: ?Object, openModal: (postData?: Object) => void, closeModal: () => void, mode: string}}
 *         The dialog's state and handlers.
 */
const usePostModal = () => {
	const [ isOpen, setIsOpen ] = useState( false );
	const [ currentPost, setCurrentPost ] = useState( null );

	const openModal = ( postData = null ) => {
		setCurrentPost( postData );
		setIsOpen( true );
	};

	const closeModal = () => {
		setIsOpen( false );
		setCurrentPost( null );
	};

	return {
		isOpen,
		currentPost,
		openModal,
		closeModal,
		mode: currentPost?.entity ? 'edit' : 'create',
	};
};

export default usePostModal;
