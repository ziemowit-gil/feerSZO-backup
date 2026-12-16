const CopyWebpackPlugin = require('copy-webpack-plugin');
const { version } = require('./package.json');

const jsFilename = `FeerHandover-${version}-${Date.now().toString(36)}.js`;

module.exports = {
  entry: './src/index.tsx',
  output: {
    filename: jsFilename,
    library: 'FeerHandover',
    libraryTarget: 'umd',
    publicPath: '/',
    globalObject: 'this',
    clean: true,
  },
  module: {
    rules: [{ test: /\.tsx?$/, use: 'ts-loader', exclude: /node_modules/ }],
  },
  resolve: { extensions: ['.js', '.tsx', '.ts'] },
  plugins: [
    new CopyWebpackPlugin({
      patterns: [{
        from: 'manifest.json',
        to: './',
        transform(content) {
          const manifest = JSON.parse(content);
          manifest.javascriptEntrypointUrl = jsFilename;
          return JSON.stringify(manifest, null, 2) + '\n';
        },
      }],
    }),
  ],
};
