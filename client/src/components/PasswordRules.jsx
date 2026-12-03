const PASSWORD_REQUIREMENTS = [
  { id: 'length', label: 'At least 8 characters', message: 'at least 8 characters', passes: (password) => Array.from(password).length >= 8 },
  { id: 'uppercase', label: 'At least 1 uppercase letter', message: 'an uppercase letter', passes: (password) => /\p{Lu}/u.test(password) },
  { id: 'lowercase', label: 'At least 1 lowercase letter', message: 'a lowercase letter', passes: (password) => /\p{Ll}/u.test(password) },
  { id: 'number', label: 'At least 1 number', message: 'a number', passes: (password) => /\p{N}/u.test(password) },
  { id: 'special', label: 'At least 1 special character', message: 'a special character', passes: (password) => /[\p{S}\p{P}]/u.test(password) },
];

export function passwordIssues(password) {
  return PASSWORD_REQUIREMENTS
    .filter((requirement) => !requirement.passes(password))
    .map((requirement) => requirement.message);
}

export function PasswordStrength({ value, isVisible }) {
  if (!isVisible) return null;

  return (
    <ul className="pw-checklist" aria-label="Password requirements">
      {PASSWORD_REQUIREMENTS.map(({ id, label, passes }) => {
        const isMet = passes(value);

        return (
          <li key={id} className={`pw-checklist-item ${isMet ? 'is-met' : ''}`} aria-label={`${label}: ${isMet ? 'met' : 'not met'}`}>
            <span className="pw-checklist-marker" aria-hidden="true">{isMet ? '✓' : '•'}</span>
            <span>{label}</span>
          </li>
        );
      })}
    </ul>
  );
}
