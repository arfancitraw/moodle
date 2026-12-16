import type { ActionType, ImportSummary } from '../types/sync';

interface SummaryBarProps {
  summary: ImportSummary;
  activeAction: ActionType | 'all';
  onSelectAction: (action: ActionType | 'all') => void;
}

const CARDS: Array<{
  key: keyof ImportSummary;
  label: string;
  filter: ActionType | 'all';
  color: string;
}> = [
  { key: 'total_rows', label: 'Total', filter: 'all', color: '#334155' },
  { key: 'created', label: 'Create', filter: 'create', color: '#15803d' },
  { key: 'updated', label: 'Update', filter: 'update', color: '#1d4ed8' },
  { key: 'unchanged', label: 'Unchanged', filter: 'unchanged', color: '#64748b' },
  { key: 'skipped', label: 'Skip', filter: 'skip', color: '#b45309' },
  { key: 'conflicts', label: 'Conflict', filter: 'conflict', color: '#b91c1c' },
];

export function SummaryBar({ summary, activeAction, onSelectAction }: SummaryBarProps) {
  return (
    <div
      style={{
        display: 'grid',
        gridTemplateColumns: 'repeat(auto-fit, minmax(120px, 1fr))',
        gap: '0.75rem',
        marginBottom: '1rem',
      }}
    >
      {CARDS.map((card) => {
        const isActive = activeAction === card.filter;
        return (
          <button
            key={card.key}
            type="button"
            onClick={() => onSelectAction(card.filter)}
            style={{
              textAlign: 'left',
              padding: '0.75rem',
              borderRadius: 8,
              border: `2px solid ${isActive ? card.color : '#e2e8f0'}`,
              backgroundColor: isActive ? '#f8fafc' : '#fff',
              cursor: 'pointer',
            }}
          >
            <div style={{ fontSize: '0.75rem', color: '#64748b', fontWeight: 600 }}>{card.label}</div>
            <div style={{ fontSize: '1.5rem', fontWeight: 700, color: card.color }}>
              {summary[card.key].toLocaleString()}
            </div>
          </button>
        );
      })}
    </div>
  );
}
