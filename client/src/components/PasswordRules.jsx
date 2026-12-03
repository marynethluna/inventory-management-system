const MIN_PASSWORD_LENGTH = 8;
const CHARACTER_TYPES = [
  { id: 'uppercase', label: 'Uppercase letters', passes: (password) => /\p{Lu}/u.test(password) },
  { id: 'lowercase', label: 'Lowercase letters', passes: (password) => /\p{Ll}/u.test(password) },
  { id: 'number', label: 'Numbers', passes: (password) => /\p{N}/u.test(password) },
  { id: 'special', label: 'Symbols and punctuation', passes: (password) => /[\p{S}\p{P}]/u.test(password) },
];

export function passwordIssues(password) {
  return Array.from(String(password ?? '')).length >= MIN_PASSWORD_LENGTH
    ? []
    : ['at least 8 characters'];
}

function getPasswordStrength(password) {
  const length = Array.from(password).length;
  const matchedTypes = CHARACTER_TYPES.filter((type) => type.passes(password)).length;
  const lengthPoints = length >= 16 ? 3 : length >= 12 ? 2 : length >= MIN_PASSWORD_LENGTH ? 1 : 0;
  const score = lengthPoints + matchedTypes;

  if (!password) return { level: 'empty', label: 'Not entered', segments: 0 };
  if (length < MIN_PASSWORD_LENGTH || score <= 2) return { level: 'weak', label: 'Weak', segments: 1 };
  if (score <= 4) return { level: 'medium', label: 'Medium', segments: 3 };

  return { level: 'strong', label: 'Strong', segments: 5 };
}

export function PasswordStrength({ value, isVisible }) {
  if (!isVisible) return null;
  const password = String(value ?? '');
  const lengthIsMet = Array.from(password).length >= MIN_PASSWORD_LENGTH;
  const strength = getPasswordStrength(password);

  return (
    <div className={`pw-strength pw-strength-${strength.level}`}>
      <div className="pw-strength-heading">
        <span>Password strength</span>
        <strong aria-live="polite">{strength.label}</strong>
      </div>
      <div
        className="pw-strength-meter"
        role="progressbar"
        aria-label="Password strength"
        aria-valuemin={0}
        aria-valuemax={5}
        aria-valuenow={strength.segments}
        aria-valuetext={strength.label}
      >
        {Array.from({ length: 5 }, (_, index) => (
          <span key={index} className={index < strength.segments ? 'is-filled' : ''} />
        ))}
      </div>
      <p className="pw-strength-hint">
        At least 8 characters are required. Character variety is optional, but can make a password stronger.
      </p>
      <ul className="pw-checklist" aria-label="Password characteristics">
        <li
          className={`pw-checklist-item ${lengthIsMet ? 'is-met' : ''}`}
          aria-label={`At least 8 characters: ${lengthIsMet ? 'met' : 'not met'}`}
        >
          <span className="pw-checklist-marker" aria-hidden="true">{lengthIsMet ? '✓' : '•'}</span>
          <span>At least 8 characters (required)</span>
        </li>
        <li className="pw-checklist-heading">Optional strength boosters</li>
        {CHARACTER_TYPES.map(({ id, label, passes }) => {
          const isPresent = passes(password);

          return (
            <li
              key={id}
              className={`pw-checklist-item ${isPresent ? 'is-met' : ''}`}
              aria-label={`${label}: ${isPresent ? 'present' : 'not present'}, optional`}
            >
              <span className="pw-checklist-marker" aria-hidden="true">{isPresent ? '✓' : '•'}</span>
              <span>{label}</span>
            </li>
          );
        })}
      </ul>
    </div>
  );
}
