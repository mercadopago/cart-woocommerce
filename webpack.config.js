const path = require( 'path' );
const defaultConfig = require( '@wordpress/scripts/config/webpack.config' );
const DependencyExtractionWebpackPlugin = require( '@woocommerce/dependency-extraction-webpack-plugin' );

// The Super Token build hands its output to the CDN scripts repo, which owns
// minification and obfuscation (babel→ES5 + terser + obfuscator), same as the v1/v2.1
// bundles. Ship it unminified so that pipeline transforms readable source once; the
// Blocks build (build:webpack) does not set this and stays minified.
const superTokenHandOff = !! process.env.ST_UNMINIFIED;

if ( ! superTokenHandOff ) {
  // WordPress 6.3 provides wp-element but no react-jsx-runtime script handle.
  // Compile block JSX against the createElement and Fragment of the host React.
  const babelLoader = defaultConfig.module?.rules?.flatMap( (rule) => rule?.use || [] )
    .find( (entry) => entry?.loader === require.resolve( 'babel-loader' ) );
  if ( ! babelLoader?.options || typeof babelLoader.options !== 'object' ) {
    throw new Error( 'Blocks JSX requires babel-loader with an options object in the @wordpress/scripts webpack configuration.' );
  }
  babelLoader.options.overrides = [
    ...( babelLoader.options.overrides || [] ),
    {
      test: path.resolve( __dirname, 'assets/js/blocks' ),
      plugins: [
        [ '@wordpress/babel-plugin-import-jsx-pragma', {
          source: '@wordpress/element',
          scopeVariable: 'createElement',
          scopeVariableFrag: 'Fragment',
          isDefault: false,
        } ],
        [ '@babel/plugin-transform-react-jsx', {
          runtime: 'classic', pragma: 'createElement', pragmaFrag: 'Fragment',
        } ],
      ],
    },
  ];
}

module.exports = {
  ...defaultConfig,
  ...( superTokenHandOff && { devtool: false } ),
  optimization: {
    ...defaultConfig.optimization,
    ...( superTokenHandOff && { minimize: false } ),
  },
  resolve: {
    ...defaultConfig.resolve,
    alias: {
      ...( defaultConfig.resolve && defaultConfig.resolve.alias ),
      '@super-token': path.resolve( __dirname, 'assets/js/checkouts/super-token' ),
    },
  },
  plugins: [
    ...defaultConfig.plugins.filter(
      (plugin) =>
        plugin.constructor.name !== 'DependencyExtractionWebpackPlugin'
    ),
    new DependencyExtractionWebpackPlugin(),
  ],
};
