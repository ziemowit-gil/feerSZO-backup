import * as React from 'react';
import * as ReactDOM from 'react-dom/client';
import HandoverPlugin from './plugin';

const uuid = document.currentScript?.getAttribute('uuid') || 'root';

ReactDOM.createRoot(document.getElementById(uuid)).render(<HandoverPlugin pluginUuid={uuid} />);
