<svg width="30" height="20" viewBox="0 0 30 20" aria-hidden="true" focusable="false">
    <path fill="#fff" d="M0 0h30v20H0z"/>
    @if($flag === 'QA')
        <path fill="#8a1538" d="M9 0h21v20H9l4-1.11-4-1.11 4-1.11-4-1.11 4-1.11-4-1.11 4-1.11-4-1.11 4-1.11-4-1.11 4-1.11-4-1.11 4-1.11-4-1.11 4-1.11-4-1.11 4-1.11z"/>
    @elseif($flag === 'OM')
        <path fill="#db161b" d="M0 0h8v7h22v6H8v7H0z"/><path fill="#00823d" d="M8 13h22v7H8z"/>
        <path stroke="#fff" stroke-width=".7" d="M2 2l4 4M6 2L2 6M4 1v4M2 4h4"/>
    @else
        <path fill="#00843d" d="M0 0h30v7H0z"/><path fill="#000" d="M0 13h30v7H0z"/><path fill="#ef3340" d="M0 0h8v20H0z"/>
    @endif
</svg>
