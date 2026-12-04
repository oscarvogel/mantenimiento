import TheoreticalCostPage from './TheoreticalCostPage.vue'
import FleetBoardPage from './FleetBoardPage.vue'
import TripsResultPage from './TripsResultPage.vue'
import TripsResultMissingAmountPage from './TripsResultMissingAmountPage.vue'

export { TheoreticalCostPage, FleetBoardPage, TripsResultPage, TripsResultMissingAmountPage }

export const managerialPagesByType = Object.freeze({
  'theoretical-cost-km': TheoreticalCostPage,
  'fleet-board': FleetBoardPage,
  'trips-result': TripsResultPage,
  'trips-result-missing-amount': TripsResultMissingAmountPage,
})
