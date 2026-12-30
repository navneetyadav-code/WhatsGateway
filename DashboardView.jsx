    function DashboardView({ go, perms }) {
      const [rg, setRg] = useState('m0'), { data: res, mutate } = useSWR('vm:dash:' + rg, rd('getDashboardData', rg), { dedupeMs: 15000, keep: true });
      // Use Hall Management green theme (#075e54 / #128c7e / #25d366)
      // Reference logic from Rental Property

      // ... implementation ...
      return <div className="p-4 space-y-4">
        {/* Reuse layout from Rental Property as discussed */}
        {/* Use CSS variables for green theme defined in CSS.html */}
      </div>;
    }
