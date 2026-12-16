import * as React from 'react';
import * as ReactDOM from 'react-dom/client';
import LekcjaPlugin from './plugin';

const uuid = document.currentScript?.getAttribute('uuid') || 'root';

ReactDOM.createRoot(document.getElementById(uuid)).render(<LekcjaPlugin pluginUuid={uuid} />);
