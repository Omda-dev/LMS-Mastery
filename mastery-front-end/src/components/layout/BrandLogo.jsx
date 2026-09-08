export function BrandLogo({ collapsed }) {
  return (
    <div className={`flex h-20 items-center overflow-hidden transition-[padding] duration-500 ease-in-out ${collapsed ? 'justify-center px-3' : 'gap-3 px-5'}`}>
      <div className="grid h-10 w-10 shrink-0 place-items-center rounded-xl bg-gradient-to-br from-mint-400 to-teal-600 font-black text-white shadow-lg shadow-teal-900/20">A</div>
      <div className={`min-w-0 overflow-hidden transition-[max-width,opacity] ease-in-out ${collapsed ? 'max-w-0 opacity-0 duration-150' : 'max-w-[180px] opacity-100 delay-200 duration-300'}`}>
        <div className="whitespace-nowrap font-bold tracking-tight text-white">AMIT Mastery</div>
        <div className="mt-0.5 whitespace-nowrap text-[10px] font-medium uppercase tracking-[0.16em] text-slate-400">Learning workspace</div>
      </div>
    </div>
  )
}
