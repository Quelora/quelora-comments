/**
 * The post form in its dialog (specs/admin-ui-porting.md T11): the admin variant with every field, and the editor
 * variant, where WordPress owns the post's fields. Both start from sample data and load nothing; saving one writes
 * a post through the API (P3), like the posts screen will.
 *
 * SPDX-License-Identifier: MIT
 */
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import Button from '@mui/material/Button';
import Stack from '@mui/material/Stack';
import PostModal from '../../components/Post/PostModal';

/** The sample post: synthetic data only. */
const SAMPLE_POST = Object.freeze( {
	title: 'Kitchen sink sample post',
	description: 'A synthetic post that shows the post form.',
	link: 'https://example.test/kitchen-sink-sample',
	config: {
		category: 'Samples',
		tags: [ 'sample', 'kitchen-sink' ],
		visibility: 'public',
		comment_status: 'open',
		language: { post_language: 'en', auto_translate: false },
	},
} );

/**
 * @return {Element} The sample.
 */
export default function PostFormSample() {
	const { t } = useTranslation();
	const [ open, setOpen ] = useState( null );
	const close = () => setOpen( null );

	return (
		<Stack direction="row" spacing={ 2 }>
			<Button
				variant="outlined"
				onClick={ () => setOpen( 'admin' ) }
				data-testid="qlc-sample-post-admin"
			>
				{ t( 'postForm.create_new' ) }
			</Button>
			<Button
				variant="outlined"
				onClick={ () => setOpen( 'editor' ) }
				data-testid="qlc-sample-post-editor"
			>
				{ t( 'postForm.edit_post' ) }
			</Button>
			{ open && (
				<PostModal
					open
					onClose={ close }
					onSave={ close }
					initialData={ SAMPLE_POST }
					mode={ open === 'admin' ? 'create' : 'edit' }
					variant={ open }
				/>
			) }
		</Stack>
	);
}
