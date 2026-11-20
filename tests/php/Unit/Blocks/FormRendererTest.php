<?php
declare(strict_types=1);

namespace Qonnect\Kobo\Tests\Unit\Blocks;

use Qonnect\Kobo\Blocks\Renderers\FormRenderer as R;
use Qonnect\Kobo\Tests\Support\FixtureForms as F;

/**
 * Kobo Form block output (FR-20, FR-21, FR-22, FR-25, FR-16, FR-47; T-B1,
 * T-B2).
 */
final class FormRendererTest extends BlockTestCase {

	private function renderer(): R {
		return new R( $this->forms );
	}

	/**
	 * @param array<string, mixed> $attributes
	 */
	private function render( array $attributes, bool $preview = false ): string {
		return $this->renderer()->render( $attributes, self::WRAPPER, $preview );
	}

	private function enketo( int $formId ): string {
		$form = $this->forms->find( $formId );
		self::assertNotNull( $form );
		self::assertNotNull( $form->enketoUrl() );
		return $form->enketoUrl();
	}

	public function test_fr21_a_fixed_height_iframe_with_its_own_scrollbar_and_a_new_tab_link(): void {
		$form = $this->publishedForm( F::GEO, [ 'site_name' ] );
		$html = $this->render(
			[
				'formId' => $form->id(),
				'height' => 640,
				'width'  => '720px',
			]
		);

		self::assertStringStartsWith( '<div ' . self::WRAPPER . '>', $html );
		self::assertStringContainsString( 'style="height:640px;max-width:720px"', $html );
		self::assertStringContainsString( '<iframe class="qonnect-form__iframe" src="' . htmlspecialchars( $this->enketo( $form->id() ), ENT_QUOTES ) . '"', $html );
		self::assertStringContainsString( 'style="height:640px" loading="lazy"', $html );
		self::assertStringNotContainsString( 'scrolling="no"', $html, 'The iframe keeps its own scrollbar' );
		self::assertStringContainsString( 'title="Form: ' . htmlspecialchars( $form->name(), ENT_QUOTES ) . '"', $html );
		self::assertStringContainsString( 'target="_blank" rel="noopener noreferrer">Open the form in a new tab<span class="screen-reader-text"> (opens in a new tab)</span></a>', $html );
		self::assertStringContainsString( 'Loading the form…', $html );
		self::assertStringNotContainsString( '<script', $html, 'No script: Enketo sends no messages' );
	}

	public function test_the_embed_args_filter_adds_encoded_arguments_except_in_the_editor(): void {
		$form = $this->publishedForm( F::GEO, [ 'site_name' ] );
		self::assertSame( [], R::embedArgs( $form ), 'No arguments by default' );

		$seen = null;
		\Brain\Monkey\Functions\when( 'apply_filters' )->alias(
			static function ( string $hook, $value, ...$args ) use ( &$seen ) {
				if ( 'qonnect_form_embed_args' !== $hook ) {
					return $value;
				}
				$seen = $args[0] ?? null;
				return [
					'd[/geo/site_name]' => 'A&B "x"',
					'n'                 => 5,
					'list'              => [ 'dropped' ],
					7                   => 'dropped',
				];
			}
		);
		$html = $this->render( [ 'formId' => $form->id() ] );
		self::assertSame( $form->id(), $seen instanceof \Qonnect\Kobo\Forms\Form ? $seen->id() : null, 'The filter gets the form' );
		self::assertStringContainsString( 'd%5B%2Fgeo%2Fsite_name%5D=A%26B%20%22x%22', $html );
		self::assertSame( 2, substr_count( $html, 'd%5B%2Fgeo%2Fsite_name%5D=' ), 'In the iframe and the new-tab link' );
		self::assertStringContainsString( 'n=5', $html );
		self::assertStringNotContainsString( 'dropped', $html, 'Only string keys with scalar values' );

		$preview = $this->render( [ 'formId' => $form->id() ], true );
		self::assertStringNotContainsString( 'd%5B', $preview, 'Never in the editor preview' );
	}

	public function test_fr47_rendering_makes_no_kobo_request(): void {
		$form   = $this->publishedForm( F::GEO, [ 'site_name' ] );
		$before = count( $this->http->requests );
		$this->render( [ 'formId' => $form->id() ] );
		self::assertCount( $before, $this->http->requests );
	}

	public function test_the_new_tab_link_opens_kobos_normal_form_address(): void {
		$form = $this->publishedForm( F::GROUPED, [ 'household/size' ] );
		$html = $this->render( [ 'formId' => $form->id() ] );
		self::assertNotNull( $form->formUrl() );
		self::assertStringContainsString( '<a href="' . $form->formUrl() . '" target="_blank"', $html );
		self::assertStringContainsString( 'src="' . $this->enketo( $form->id() ) . '"', $html, 'The iframe keeps the /i/ address' );

		$old = $this->publishedForm( F::GEO, [ 'site_name' ], true, false );
		self::assertNull( $old->formUrl(), 'Imported before the address was stored' );
		self::assertStringContainsString( '<a href="' . $this->enketo( $old->id() ) . '" target="_blank"', $this->render( [ 'formId' => $old->id() ] ), 'Falls back to the iframe address' );
	}

	public function test_fr22_language_and_return_page_are_ignored(): void {
		$form = $this->publishedForm( F::GROUPED, [ 'household/size' ] );
		$html = $this->render(
			[
				'formId'    => $form->id(),
				'lang'      => 'Hausa (ha)',
				'returnUrl' => 'https://example.org/thanks/',
			]
		);
		self::assertStringNotContainsString( 'lang=', $html );
		self::assertStringNotContainsString( 'return_url', $html );
		self::assertStringNotContainsString( 'example.org', $html );
	}

	public function test_heights_and_widths_are_clamped(): void {
		self::assertSame( R::HEIGHT_MIN, R::height( 10 ) );
		self::assertSame( R::HEIGHT_MAX, R::height( 99999 ) );
		self::assertSame( R::HEIGHT_DEFAULT, R::height( 'tall' ) );
		self::assertSame( '100%', R::width( 'calc(100% - 1px); color:red' ) );
		self::assertSame( '100%', R::width( '5%' ) );
		self::assertSame( '75%', R::width( '75%' ) );
		self::assertSame( '100%', R::width( '50px' ) );
	}

	public function test_text_is_escaped(): void {
		$form = $this->publishedForm( F::GEO, [ 'site_name' ] );
		$html = $this->render(
			[
				'formId'      => $form->id(),
				'loadingText' => '<b>Wait</b> "now"',
			]
		);
		self::assertStringContainsString( '&lt;b&gt;Wait&lt;/b&gt; &quot;now&quot;', $html );
		self::assertStringNotContainsString( '<b>', $html );
	}

	public function test_media_and_location_questions_ask_for_their_permissions(): void {
		$form = $this->publishedForm( F::GEO, [ 'site_name' ] );
		self::assertStringContainsString( 'allow="geolocation; camera"', $this->render( [ 'formId' => $form->id() ] ) );
		$plain = $this->publishedForm( F::GROUPED, [ 'household/size' ] );
		self::assertStringNotContainsString( 'allow=', $this->render( [ 'formId' => $plain->id() ] ) );
	}

	public function test_fr16_an_unpublished_or_missing_form_renders_nothing_for_visitors(): void {
		$form = $this->publishedForm( F::GEO, [ 'site_name' ], false );
		self::assertSame( '', $this->render( [ 'formId' => $form->id() ] ) );
		self::assertSame( '', $this->render( [ 'formId' => 987654 ] ) );
		self::assertSame( '', $this->render( [] ) );

		self::assertStringContainsString( 'This form is not published', $this->render( [ 'formId' => $form->id() ], true ) );
		self::assertStringContainsString( 'no longer registered', $this->render( [ 'formId' => 987654 ], true ) );
		self::assertStringNotContainsString( 'iframe', $this->render( [ 'formId' => $form->id() ], true ) );
	}

	public function test_fr25_a_form_that_is_not_deployed_shows_the_unavailable_message(): void {
		$form = $this->publishedForm( F::GEO, [ 'site_name' ] );
		$this->wpdb->rows['wp_qonnect_forms'][ $form->id() ]['enketo_url'] = null;

		self::assertSame( '<div ' . self::WRAPPER . '><p class="qonnect-form__unavailable">This form is not available right now.</p></div>', $this->render( [ 'formId' => $form->id() ] ) );
		self::assertStringContainsString(
			'Back next week &amp; thanks',
			$this->render(
				[
					'formId'             => $form->id(),
					'unavailableMessage' => 'Back next week & thanks',
				]
			)
		);
		self::assertStringNotContainsString( 'login', $this->render( [ 'formId' => $form->id() ] ), 'The FR-25 login warning is for the editor only' );
	}
}
